<?php

declare(strict_types=1);

namespace Drupal\helper_module\Plugin\Helper;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\Routing\RedirectDestinationInterface;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;
use Drupal\helper_module\Attribute\Helper;
use Drupal\user\UserAuthenticationInterface;
use Drupal\user\UserFloodControlInterface;
use Drupal\user\UserInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\SessionInterface;

/**
 * "Confirm it's you": the member's password again before a sensitive action.
 *
 * One check any sensitive action can ask for (turning Private account off is
 * the first). Callers test isConfirmed() and, when it is FALSE, send the
 * member to url(), which comes back to the page they were on.
 *
 * A confirmation lasts WINDOW seconds from the moment it is made; activity
 * does not extend it. It is kept in the member's session, so logging out
 * ends it, and logging in (by password or one-time link) does not count.
 *
 * Methods: the password only for now (confirmPassword()). TFA, passkeys and
 * social sign-in can be added later as their own methods that end in
 * markConfirmed().
 *
 * Wrong passwords count against core's login flood limits (user.flood
 * config), with the same events and identifier as UserLoginForm, so guesses
 * here and on the login form share one lockout. Core's UserFloodSubscriber
 * logs a lockout; this logs each wrong password.
 *
 * Page: /user/confirm (route helper_module.confirm_identity,
 * Drupal\helper_module\Form\ConfirmIdentityForm).
 */
#[Helper(
  id: 'confirm_identity',
  label: new TranslatableMarkup('Confirm it is you'),
  description: new TranslatableMarkup('Asks members for their password again before sensitive actions.'),
  weight: 60,
)]
class ConfirmIdentityHelper extends HelperBase implements ContainerFactoryPluginInterface {

  /**
   * Seconds a confirmation lasts.
   */
  public const WINDOW = 600;

  /**
   * Session key holding ['uid' => int, 'time' => int].
   */
  public const SESSION_KEY = 'helper_module.confirmed_identity';

  /**
   * Constructs a ConfirmIdentityHelper object.
   */
  public function __construct(
    array $configuration,
    string $plugin_id,
    mixed $plugin_definition,
    private readonly AccountProxyInterface $currentUser,
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly object $userAuth,
    private readonly UserFloodControlInterface $userFloodControl,
    private readonly ConfigFactoryInterface $configFactory,
    private readonly RequestStack $requestStack,
    private readonly TimeInterface $time,
    private readonly RedirectDestinationInterface $redirectDestination,
    private readonly LoggerChannelFactoryInterface $loggerFactory,
  ) {
    parent::__construct($configuration, $plugin_id, $plugin_definition);
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): static {
    return new static(
      $configuration,
      $plugin_id,
      $plugin_definition,
      $container->get('current_user'),
      $container->get('entity_type.manager'),
      $container->get('user.auth'),
      $container->get('user.flood_control'),
      $container->get('config.factory'),
      $container->get('request_stack'),
      $container->get('datetime.time'),
      $container->get('redirect.destination'),
      $container->get('logger.factory'),
    );
  }

  /**
   * Whether the current member confirmed it was them in the last WINDOW.
   */
  public function isConfirmed(): bool {
    $uid = (int) $this->currentUser->id();
    if ($uid < 1) {
      return FALSE;
    }
    $data = $this->session()?->get(self::SESSION_KEY);
    if (!is_array($data) || (int) ($data['uid'] ?? 0) !== $uid) {
      return FALSE;
    }
    $age = $this->time->getRequestTime() - (int) ($data['time'] ?? 0);
    return $age >= 0 && $age < self::WINDOW;
  }

  /**
   * Checks the current member's password and, if right, confirms them.
   *
   * @param string $password
   *   The password as typed.
   *
   * @return \Drupal\Core\StringTranslation\TranslatableMarkup|null
   *   NULL when confirmed, otherwise the message to show.
   */
  public function confirmPassword(#[\SensitiveParameter] string $password): ?TranslatableMarkup {
    $account = $this->currentAccount();
    if (!$account) {
      return $this->t('Log in first.');
    }
    if (!$this->userAuth instanceof UserAuthenticationInterface) {
      $this->logger()->error('Confirm it is you: the user.auth service does not implement UserAuthenticationInterface.');
      return $this->t('Your password can’t be checked right now. Try again later.');
    }

    // The same limits, events and identifier as UserLoginForm.
    $flood = $this->configFactory->get('user.flood');
    if (!$this->userFloodControl->isAllowed('user.failed_login_ip', $flood->get('ip_limit'), $flood->get('ip_window'))) {
      return $this->blockedMessage();
    }
    $identifier = $flood->get('uid_only')
      ? (string) $account->id()
      : $account->id() . '-' . $this->requestStack->getCurrentRequest()?->getClientIp();
    if (!$this->userFloodControl->isAllowed('user.failed_login_user', $flood->get('user_limit'), $flood->get('user_window'), $identifier)) {
      return $this->blockedMessage();
    }

    $password = trim($password);
    if ($password !== '' && $this->userAuth->authenticateAccount($account, $password)) {
      $this->userFloodControl->clear('user.failed_login_user', $identifier);
      $this->markConfirmed();
      return NULL;
    }

    $this->userFloodControl->register('user.failed_login_ip', $flood->get('ip_window'));
    $this->userFloodControl->register('user.failed_login_user', $flood->get('user_window'), $identifier);
    $this->logger()->notice('Confirm it is you: wrong password for member @uid.', ['@uid' => $account->id()]);
    return $this->t('That password isn’t right.');
  }

  /**
   * The "Confirm it's you" page, coming back to $destination afterwards.
   *
   * @param string|null $destination
   *   A local path with query, such as /user/39/edit. Defaults to the
   *   current page (or its own destination).
   */
  public function url(?string $destination = NULL): Url {
    return Url::fromRoute('helper_module.confirm_identity', [], [
      'query' => ['destination' => $destination ?? $this->redirectDestination->get()],
    ]);
  }

  /**
   * Records that the current member has just confirmed it was them.
   *
   * Only for this helper's methods, after they have checked the member.
   */
  protected function markConfirmed(): void {
    $uid = (int) $this->currentUser->id();
    $session = $this->session();
    if ($uid > 0 && $session) {
      $session->set(self::SESSION_KEY, [
        'uid' => $uid,
        'time' => $this->time->getRequestTime(),
      ]);
    }
  }

  /**
   * The current member's account, if logged in and active.
   */
  protected function currentAccount(): ?UserInterface {
    if ($this->currentUser->isAnonymous()) {
      return NULL;
    }
    $account = $this->entityTypeManager->getStorage('user')->load($this->currentUser->id());
    return ($account instanceof UserInterface && $account->isActive()) ? $account : NULL;
  }

  /**
   * The current request's session, if it has one.
   */
  protected function session(): ?SessionInterface {
    $request = $this->requestStack->getCurrentRequest();
    return ($request && $request->hasSession()) ? $request->getSession() : NULL;
  }

  /**
   * The message shown while flood control blocks this member or address.
   */
  protected function blockedMessage(): TranslatableMarkup {
    return $this->t('Too many wrong passwords. Try again later, or <a href=":url">reset your password</a>.', [
      ':url' => Url::fromRoute('user.pass')->toString(),
    ]);
  }

  /**
   * The helper_module log channel.
   */
  protected function logger(): LoggerInterface {
    return $this->loggerFactory->get('helper_module');
  }

}
