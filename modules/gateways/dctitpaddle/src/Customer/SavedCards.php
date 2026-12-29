<?php

declare(strict_types=1);

namespace DCTIT\Paddle\Customer;

use DCTIT\Paddle\Api\PaddleApi;
use DCTIT\Paddle\Config\Settings;
use DCTIT\Paddle\Support\Logger;

/**
 * Cards that customers chose to save in Paddle's window. Paddle keeps them. We
 * can show and delete them, and offer them at the next payment.
 */
final class SavedCards
{
    public function __construct(
        private readonly PaddleApi $api,
        private readonly Settings $settings,
        private readonly CustomerService $customers,
        private readonly Logger $logger,
    ) {
    }

    /** Without asking Paddle, so the menu can use it on every page. */
    public function mayHave(int $clientId): bool
    {
        return $this->customer($clientId) !== null;
    }

    /** @return array[] */
    public function listFor(int $clientId): array
    {
        $customer = $this->customer($clientId);

        if ($customer === null) {
            return [];
        }

        return array_map(static function (array $method): array {
            $card = $method['card'] ?? null;

            return [
                'id'      => (string) $method['id'],
                'name'    => $card !== null
                    ? self::brand((string) $card['type']) . ' ' . $card['last4']
                    : trim(self::brand((string) $method['type']) . ' ' . ($method['paypal']['email'] ?? '')),
                'expires' => $card !== null ? sprintf('%02d/%d', $card['expiry_month'], $card['expiry_year']) : '',
            ];
        }, $this->api->call('GET', '/customers/' . $customer . '/payment-methods?per_page=50')['data']);
    }

    /** The customer is in the address, so nobody can delete the card of another one. */
    public function remove(int $clientId, string $id): bool
    {
        $customer = $this->customer($clientId);

        if ($customer === null || preg_match('/^paymtd_[a-z\d]{26}$/', $id) !== 1) {
            return false;
        }

        $this->api->call('DELETE', '/customers/' . $customer . '/payment-methods/' . $id);
        $this->logger->activity('saved card ' . $id . ' was deleted by the client', $clientId);

        return true;
    }

    /** Lets Paddle's window show the saved cards. Without it the payment still works. */
    public function token(int $clientId): ?string
    {
        try {
            $customer = $this->customer($clientId);

            return $customer === null ? null
                : (string) $this->api->call('POST', '/customers/' . $customer . '/auth-token')['data']['customer_auth_token'];
        } catch (\Throwable $e) {
            $this->logger->activity('saved cards are not offered: ' . $e->getMessage(), $clientId);

            return null;
        }
    }

    private function customer(int $clientId): ?string
    {
        return $this->settings->savedCardsEnabled() && $this->customers->maySeeSavedCards($clientId)
            ? (string) $this->customers->known($clientId)->customer_id
            : null;
    }

    /** "mastercard" becomes "Mastercard", "american_express" becomes "American Express". */
    public static function brand(string $type): string
    {
        return $type === 'paypal' ? 'PayPal' : ucwords(str_replace('_', ' ', $type));
    }
}
