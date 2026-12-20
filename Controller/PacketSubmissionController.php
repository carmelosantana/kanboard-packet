<?php

declare(strict_types=1);

namespace Kanboard\Plugin\Packet\Controller;

use Kanboard\Controller\BaseController;
use Kanboard\Plugin\Packet\Model\ResendService;
use Kanboard\Plugin\Packet\Model\SubmissionFields;
use Kanboard\Plugin\Packet\Model\SubmissionService;
use Throwable;

final class PacketSubmissionController extends BaseController
{
    public function submit(): void
    {
        $this->response->withHeader('Cache-Control', 'no-store')
            ->withHeader('Vary', 'Origin, Accept')
            ->withHeader('X-Content-Type-Options', 'nosniff');
        $result = SubmissionService::result(503);
        try {
            if (($this->container['packetSessionFree'] ?? false) === true) {
                if (!$this->request->isPost()) {
                    $this->response->withHeader('Allow', 'POST');
                    $result = SubmissionService::result(405);
                } else {
                    $result = $this->receive();
                }
            }
            $this->renderResult($result);
        } catch (Throwable) {
            $this->logger->error('Packet intake response failed.');
            $this->response->text(SubmissionService::MESSAGES[503], 503);
        }
    }

    private function receive(): array
    {
        $formId = $this->request->getStringParam('form_id');
        $origin = $this->request->getHeader('Origin');
        return (new SubmissionService($this->container))->handle(
            is_string($formId) ? $formId : '',
            is_string($origin) ? $origin : '',
            $this->request->getServerVariable('CONTENT_TYPE'),
            $this->request->getServerVariable('REMOTE_ADDR'),
            $this->readBody(...),
        );
    }

    private function readBody(): string|false
    {
        $length = $this->request->getServerVariable('CONTENT_LENGTH');
        if (ctype_digit($length) && (int) $length > SubmissionFields::BODY_BYTES) {
            return str_repeat(' ', SubmissionFields::BODY_BYTES + 1);
        }
        return file_get_contents('php://input', length: SubmissionFields::BODY_BYTES + 1);
    }

    public function resend(): void
    {
        $this->response->withHeader('Cache-Control', 'no-store')->withHeader('X-Content-Type-Options', 'nosniff');
        $result = ResendService::unavailable();
        if (($this->container['packetSessionFree'] ?? false) === true) {
            if (!$this->request->isPost()) {
                $this->response->withHeader('Allow', 'POST');
                $result = ResendService::error(405, 'method_not_allowed', 'Use POST.');
            } else {
                $key = $this->request->getHeader('Idempotency-Key');
                $result = (new ResendService($this->container))->handle(
                    $this->request->getHeader('Authorization'),
                    $this->request->getServerVariable('CONTENT_TYPE'),
                    $this->request->getServerVariable('REMOTE_ADDR'),
                    $this->readBody(...),
                    $key === '' ? null : $key,
                );
            }
        }
        if (isset($result['retry'])) {
            $this->response->withHeader('Retry-After', (string) $result['retry']);
        }
        $this->response->json($result['body'], $result['status']);
    }

    private function renderResult(array $result): void
    {
        if ($result['origin'] !== null) {
            $this->response->withHeader('Access-Control-Allow-Origin', $result['origin']);
        }
        if (isset($result['retry'])) {
            $this->response->withHeader('Retry-After', (string) $result['retry'])
                ->withHeader('Access-Control-Expose-Headers', 'Retry-After');
        }
        if (preg_match('~(?:\A|,)\s*application/json\s*(?:,|\z)~i', $this->request->getHeader('Accept')) === 1) {
            $response = ['message' => $result['message']];
            if (isset($result['fields'])) {
                $response['fields'] = $result['fields'];
            }
            $this->response->withStatusCode($result['status'])->withContentType('application/json; charset=utf-8')
                ->withBody(json_encode($response, JSON_THROW_ON_ERROR))->send();
            return;
        }
        $html = $this->template->render('Packet:submission/result', ['message' => $result['message']]);
        $this->response->html($html, $result['status']);
    }
}
