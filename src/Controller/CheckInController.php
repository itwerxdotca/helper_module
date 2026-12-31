<?php

declare(strict_types=1);

namespace Drupal\helper_module\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\helper_module\Plugin\Helper\HelperManager;
use Drupal\node\NodeInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * Checks the member in to a listing or point of interest.
 *
 * POST /check-in/{node} with JSON {"latitude": number, "longitude": number,
 * "accuracy": metres, "public": true|false} and core's X-CSRF-Token header
 * from /session/token. Answers JSON {"status", "reasons", "message"}; the
 * rules and the answers are in CheckInHelper::checkIn(). The message is
 * plain text, so show it as text, not as HTML.
 */
class CheckInController extends ControllerBase {

  /**
   * HTTP code for each status; any other is a 500.
   */
  protected const CODES = [
    'verified' => 200,
    'not_verified' => 200,
    'invalid' => 400,
    'denied' => 403,
    'already' => 409,
    'busy' => 409,
  ];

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
   * Saves a check-in and says whether it is verified.
   */
  public function checkIn(Request $request, NodeInterface $node): JsonResponse {
    $data = json_decode((string) $request->getContent(), TRUE);
    $data = is_array($data) ? $data : [];
    try {
      $helper = $this->helperManager->createInstance('check_in');
      if (!method_exists($helper, 'checkIn')) {
        throw new \LogicException('The CheckInHelper plugin is missing the required method checkIn.');
      }
      // Make public is on only when sent as true.
      $result = $helper->checkIn(
        $node,
        $this->currentUser(),
        $data['latitude'] ?? NULL,
        $data['longitude'] ?? NULL,
        $data['accuracy'] ?? NULL,
        ($data['public'] ?? FALSE) === TRUE,
      );
    }
    catch (\Exception $e) {
      // CheckInHelper catches its own errors, so this is a loading error and
      // never holds the member's location.
      $this->getLogger('helper_module')->error('An error occurred while loading the CheckInHelper plugin: @message', [
        '@message' => $e->getMessage(),
      ]);
      $result = [
        'status' => 'error',
        'reasons' => [],
        'message' => (string) $this->t("Your check-in couldn't be saved. Please try again."),
      ];
    }
    $response = new JsonResponse($result, self::CODES[$result['status']] ?? 500);
    $response->headers->set('Cache-Control', 'no-store, private');
    return $response;
  }

}
