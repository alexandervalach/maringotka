<?php

declare(strict_types=1);

namespace App\Presenters;

use App\Model\ComgateNotificationProcessor;
use InvalidArgumentException;
use Nette\Application\Responses\TextResponse;
use Nette\Application\UI\Presenter;
use Throwable;

final class ComgateWebhookPresenter extends Presenter
{
  public function __construct(private readonly ComgateNotificationProcessor $processor)
  {
    parent::__construct();
  }

  public function actionDefault(): void
  {
    $httpRequest = $this->getHttpRequest();
    $httpResponse = $this->getHttpResponse();
    $httpResponse->setHeader('Cache-Control', 'no-store');
    $httpResponse->setHeader('X-Robots-Tag', 'noindex, nofollow');
    $httpResponse->setHeader('X-Content-Type-Options', 'nosniff');

    if (!$httpRequest->isMethod('POST')) {
      $httpResponse->setHeader('Allow', 'POST');
      $this->respond(405, 'Method Not Allowed');
    }

    if (getenv('COMGATE_WEBHOOK_ENABLED') !== '1') {
      $this->respond(503, 'Service Unavailable');
    }

    $contentType = strtolower(trim(explode(';', $httpRequest->getHeader('Content-Type') ?? '', 2)[0]));
    if ($contentType !== 'application/json') {
      $this->respond(415, 'Unsupported Media Type');
    }

    $contentLength = $httpRequest->getHeader('Content-Length');
    if ($contentLength !== null && (!ctype_digit($contentLength) || (int) $contentLength > 16_384)) {
      $this->respond(413, 'Payload Too Large');
    }

    $rawJson = $httpRequest->getRawBody();
    if (!is_string($rawJson) || $rawJson === '') {
      $this->respond(400, 'Bad Request');
    }

    if (strlen($rawJson) > 16_384) {
      $this->respond(413, 'Payload Too Large');
    }

    try {
      $this->processor->process($rawJson);
    } catch (InvalidArgumentException) {
      $this->respond(403, 'Forbidden');
    } catch (Throwable $exception) {
      error_log('Comgate webhook: ' . $exception::class);
      $this->respond(503, 'Service Unavailable');
    }

    $this->respond(200, 'OK');
  }

  private function respond(int $status, string $message): never
  {
    $this->getHttpResponse()->setCode($status);
    $this->getHttpResponse()->setContentType('text/plain', 'UTF-8');
    $this->sendResponse(new TextResponse($message));
  }
}
