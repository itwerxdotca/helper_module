<?php

declare(strict_types=1);

namespace Drupal\helper_module\Form;

use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Drupal\helper_module\Plugin\Helper\ConfirmIdentityHelper;
use Drupal\helper_module\Plugin\Helper\HelperManager;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * "Confirm it's you" (/user/confirm): one Password box and Confirm.
 *
 * The check itself is ConfirmIdentityHelper::confirmPassword(). On success
 * the member goes back to the ?destination= page (core's
 * RedirectResponseSubscriber applies it and refuses other sites), or to
 * their profile when there is none.
 */
class ConfirmIdentityForm extends FormBase {

  public function __construct(
    protected HelperManager $helperManager,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('plugin.manager.helper'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'helper_module_confirm_identity_form';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $form['intro'] = [
      '#type' => 'html_tag',
      '#tag' => 'p',
      '#value' => $this->t('For your security, enter your password to continue. You won’t be asked again for @minutes minutes.', [
        '@minutes' => (int) (ConfirmIdentityHelper::WINDOW / 60),
      ]),
    ];
    $form['pass'] = [
      '#type' => 'password',
      '#title' => $this->t('Password'),
      '#size' => 25,
      '#required' => TRUE,
      '#attributes' => [
        'autocomplete' => 'current-password',
        'autofocus' => 'autofocus',
      ],
      '#description' => $this->t('<a href=":url">Forgot your password?</a>', [
        ':url' => Url::fromRoute('user.pass')->toString(),
      ]),
    ];
    $form['actions'] = ['#type' => 'actions'];
    $form['actions']['submit'] = [
      '#type' => 'submit',
      '#value' => $this->t('Confirm'),
      '#button_type' => 'primary',
    ];
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function validateForm(array &$form, FormStateInterface $form_state): void {
    if ($form_state->getErrors()) {
      return;
    }
    try {
      $helper = $this->helperManager->createInstance('confirm_identity');
      if (!method_exists($helper, 'confirmPassword')) {
        throw new \LogicException('The ConfirmIdentityHelper plugin is missing the required method confirmPassword.');
      }
      $error = $helper->confirmPassword((string) $form_state->getValue('pass'));
    }
    catch (\Exception $e) {
      $this->logger('helper_module')->error('An error occurred while loading the ConfirmIdentityHelper plugin: @message', [
        '@message' => $e->getMessage(),
      ]);
      $error = $this->t('Your password can’t be checked right now. Try again later.');
    }
    if ($error) {
      $form_state->setErrorByName('pass', $error);
    }
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    // A ?destination= in the address takes over from this.
    $form_state->setRedirect('entity.user.canonical', ['user' => $this->currentUser()->id()]);
  }

}
