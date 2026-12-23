<?php

declare(strict_types=1);

namespace Drupal\helper_module\Plugin\Validation\Constraint;

use Drupal\Component\Plugin\PluginManagerInterface;
use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\user\UserInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;

/**
 * Validates PrivateAccountConfirmedConstraint through ProfilePrivacyHelper.
 *
 * Fails closed: if the helper can't be loaded, saving an account as public
 * is refused.
 */
class PrivateAccountConfirmedConstraintValidator extends ConstraintValidator implements ContainerInjectionInterface {

  public function __construct(
    protected PluginManagerInterface $helperManager,
    protected LoggerChannelFactoryInterface $loggerFactory,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('plugin.manager.helper'),
      $container->get('logger.factory'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function validate(mixed $items, Constraint $constraint): void {
    if (!$items instanceof FieldItemListInterface || !$items->getEntity() instanceof UserInterface) {
      return;
    }
    try {
      $privacy_helper = $this->helperManager->createInstance('profile_privacy');
      if (!method_exists($privacy_helper, 'needsConfirmToGoPublic')) {
        throw new \LogicException('The ProfilePrivacyHelper plugin is missing the required method needsConfirmToGoPublic.');
      }
      $refuse = $privacy_helper->needsConfirmToGoPublic($items->getEntity());
    }
    catch (\Exception $e) {
      $this->loggerFactory->get('helper_module')->error('An error occurred while loading the ProfilePrivacyHelper plugin: @message', [
        '@message' => $e->getMessage(),
      ]);
      $refuse = (string) $items->value === '0';
    }
    if ($refuse) {
      $this->context->addViolation($constraint->message);
    }
  }

}
