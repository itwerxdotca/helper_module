<?php

declare(strict_types=1);

namespace Drupal\helper_module\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Url;
use Drupal\helper_module\Plugin\Helper\HelperManager;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Opens a member's notification and clears their unread count.
 *
 * GET /user/notifications/{id}/open marks the notification as seen and goes
 * to what it is about; someone else's notification is "not found". POST
 * /user/notifications/seen marks all of the member's own as seen. The logic
 * is in NotificationHelper.
 */
class NotificationController extends ControllerBase {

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
   * Goes to what a notification is about.
   */
  public function open(int $id): RedirectResponse {
    $path = NULL;
    try {
      $helper = $this->helperManager->createInstance('notifications');
      if (!method_exists($helper, 'open')) {
        throw new \LogicException('The NotificationHelper plugin is missing the required method open.');
      }
      $path = $helper->open($id, (int) $this->currentUser()->id());
    }
    catch (\Exception $e) {
      $this->logError($e);
    }
    if ($path === NULL) {
      throw new NotFoundHttpException();
    }
    $response = new RedirectResponse(Url::fromUserInput($path)->toString(TRUE)->getGeneratedUrl());
    $response->headers->set('Cache-Control', 'no-store, private');
    return $response;
  }

  /**
   * Marks all of the member's notifications as seen.
   */
  public function seen(): JsonResponse {
    $ok = FALSE;
    try {
      $helper = $this->helperManager->createInstance('notifications');
      if (!method_exists($helper, 'markAllSeen')) {
        throw new \LogicException('The NotificationHelper plugin is missing the required method markAllSeen.');
      }
      $helper->markAllSeen((int) $this->currentUser()->id());
      $ok = TRUE;
    }
    catch (\Exception $e) {
      $this->logError($e);
    }
    $response = new JsonResponse(['ok' => $ok], $ok ? 200 : 500);
    $response->headers->set('Cache-Control', 'no-store, private');
    return $response;
  }

  /**
   * Logs a failed helper call.
   */
  private function logError(\Exception $e): void {
    $this->getLogger('helper_module')->error('An error occurred while loading the NotificationHelper plugin: @message', [
      '@message' => $e->getMessage(),
    ]);
  }

}
