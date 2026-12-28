<?php

declare(strict_types=1);

namespace DCTIT\Paddle\Support;

use DCTIT\Paddle\Config\Settings;

/** API calls go to the Module Log (only when debug logging is on), payments to the Gateway Log. */
final class Logger
{
    public function __construct(private readonly Settings $settings)
    {
    }

    public function api(string $action, mixed $request, mixed $response): void
    {
        if (!$this->settings->debugLogging() || !function_exists('logModuleCall')) {
            return;
        }

        logModuleCall(Settings::GATEWAY, $action, $request, $response, '', array_filter([
            $this->settings->apiKey(),
            $this->settings->webhookSecret(),
            // Opens the saved cards of a customer for 30 minutes.
            is_array($response) ? (string) ($response['data']['customer_auth_token'] ?? '') : '',
        ]));
    }

    public function transaction(array $data, string $status): void
    {
        if (function_exists('logTransaction')) {
            logTransaction(Settings::GATEWAY, $data, $status);
        }
    }

    public function activity(string $message, int $clientId = 0): void
    {
        if (function_exists('logActivity')) {
            logActivity('Paddle: ' . $message, $clientId);
        }
    }

    /** Something a person must look at: Gateway Log, Activity Log and an email to staff. */
    public function alertStaff(string $subject, string $message, array $data = [], int $clientId = 0): void
    {
        $this->transaction(['message' => $message] + $data, 'Needs attention');
        $this->activity($subject . '. ' . $message, $clientId);

        try {
            localAPI('SendAdminEmail', [
                'customsubject' => 'Paddle: ' . $subject,
                'custommessage' => nl2br(htmlspecialchars($message)),
                'type'          => 'account',
            ]);
        } catch (\Throwable) {
            // It is in the logs already.
        }
    }
}
