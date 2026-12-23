<?php

declare(strict_types=1);

namespace Drupal\helper_module\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\helper_module\Plugin\Helper\HelperManager;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * "Confirm it's you" from a pop-up: the password in, JSON out.
 *
 * POST /user/confirm/check (route helper_module.confirm_identity_check:
 * signed-in members, with a CSRF token) with {"password": "..."}. Answers
 * {"ok": true} once ConfirmIdentityHelper::confirmPassword() accepts it
 * (same check, 10 minutes and login lockout as /user/confirm), otherwise
 * {"ok": false, "message": "..."} for the pop-up to show. Used by the
 * "Make your account public?" pop-up (ProfilePrivacyHelper, the theme's
 * js/header-height.js).
 */
class ConfirmIdentityController extends ControllerBase {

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
   * Checks the current member's password.
   */
  public function check(Request $request): JsonResponse {
    $data = json_decode((string) $request->getContent(), TRUE);
    $password = is_array($data) && is_string($data['password'] ?? NULL) ? $data['password'] : '';
    if (trim($password) === '') {
      $error = $this->t('Enter your password.');
    }
    else {
      try {
        $helper = $this->helperManager->createInstance('confirm_identity');
        if (!method_exists($helper, 'confirmPassword')) {
          throw new \LogicException('The ConfirmIdentityHelper plugin is missing the required method confirmPassword.');
        }
        $error = $helper->confirmPassword($password);
      }
      catch (\Exception $e) {
        $this->getLogger('helper_module')->error('An error occurred while loading the ConfirmIdentityHelper plugin: @message', [
          '@message' => $e->getMessage(),
        ]);
        $error = $this->t('Your password can’t be checked right now. Try again later.');
      }
    }
    $response = new JsonResponse([
      'ok' => $error === NULL,
      'message' => $error === NULL ? '' : (string) $error,
    ]);
    $response->headers->set('Cache-Control', 'no-store, private');
    return $response;
  }

}
