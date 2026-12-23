<?php

declare(strict_types=1);

namespace Drupal\helper_module\Plugin\DanseRecipientSelection;

use Drupal\Component\Plugin\PluginManagerInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\danse\Attribute\DanseRecipientSelection;
use Drupal\danse\PayloadInterface;
use Drupal\danse\RecipientSelectionBase;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Notifies the members named in the DANSE event.
 *
 * DANSE's own choices are everyone with a role, or an ECA model that isn't
 * told which event it is for. The rules and the opt-outs are in
 * NotificationHelper::recipients(). On an error nobody is notified, so no
 * opt-out is ever passed over.
 */
#[DanseRecipientSelection(
  id: 'helper_module_member_in_event',
  label: new TranslatableMarkup('Members named in the event'),
  description: new TranslatableMarkup('The members the event names, minus those who opted out.'),
)]
class MemberInEvent extends RecipientSelectionBase {

  /**
   * The Helper plugin manager.
   */
  protected PluginManagerInterface $helperManager;

  /**
   * The logger factory.
   */
  protected LoggerChannelFactoryInterface $loggerFactory;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): static {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->helperManager = $container->get('plugin.manager.helper');
    $instance->loggerFactory = $container->get('logger.factory');
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  public function getRecipients(PayloadInterface $payload): array {
    try {
      $notification_helper = $this->helperManager->createInstance('notifications');
      if (method_exists($notification_helper, 'recipients')) {
        return $notification_helper->recipients($payload->prepareArray()['data'] ?? NULL);
      }
      throw new \LogicException('The NotificationHelper plugin is missing the required method recipients.');
    }
    catch (\Exception $e) {
      $this->loggerFactory->get('helper_module')->error('An error occurred while loading the NotificationHelper plugin: @message', [
        '@message' => $e->getMessage(),
      ]);
      return [];
    }
  }

}
