<?php

declare(strict_types=1);

namespace Drupal\helper_module\Plugin\Validation\Constraint;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Validation\Attribute\Constraint;
use Symfony\Component\Validator\Attribute\HasNamedArguments;
use Symfony\Component\Validator\Constraint as SymfonyConstraint;

/**
 * A member makes their own account public only after "Confirm it's you".
 *
 * Added to field_private_account by
 * helper_module_entity_bundle_field_info_alter(); the check is
 * ProfilePrivacyHelper::needsConfirmToGoPublic().
 */
#[Constraint(
  id: 'HelperModulePrivateAccountConfirmed',
  label: new TranslatableMarkup('Confirm it is you before making an account public', [], ['context' => 'Validation'])
)]
class PrivateAccountConfirmedConstraint extends SymfonyConstraint {

  #[HasNamedArguments]
  public function __construct(
    mixed $options = NULL,
    public $message = 'Confirm it’s you before making your account public.',
    ?array $groups = NULL,
    mixed $payload = NULL,
  ) {
    parent::__construct($options, $groups, $payload);
  }

}
