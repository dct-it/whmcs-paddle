<?php

declare(strict_types=1);

namespace DCTIT\Paddle\Customer;

use DCTIT\Paddle\Api\ApiException;
use DCTIT\Paddle\Api\PaddleApi;
use DCTIT\Paddle\Storage\Customers;
use DCTIT\Paddle\Support\Lock;
use DCTIT\Paddle\Support\Logger;

/**
 * Keeps one Paddle customer, one address and one business for each client.
 *
 * Paddle makes a new address each time an address is sent to its checkout as
 * text, even when it has the same one already. So the checkout never gets an
 * address from us, only a payment that has these saved IDs.
 */
final class CustomerService
{
    public function __construct(
        private readonly PaddleApi $api,
        private readonly Customers $customers,
        private readonly Logger $logger,
    ) {
    }

    /**
     * Paddle's IDs for this client, with today's details from WHMCS. Asks
     * Paddle only when something is new or changed.
     *
     * @param bool $fresh Look everything up again, because a saved ID was refused.
     * @return array{customer:string,address:?string,business:?string}
     */
    public function ensure(int $clientId, bool $fresh = false): array
    {
        return Lock::run('client_' . $clientId, function () use ($clientId, $fresh): array {
            if ($fresh) {
                $this->customers->forget($clientId);
            }

            $client = ClientDetails::load($clientId);

            try {
                return $this->sync($client);
            } catch (ApiException $e) {
                if ($fresh || !$e->isStaleReference()) {
                    throw $e;
                }

                $this->customers->forget($clientId);

                return $this->sync($client);
            }
        });
    }

    /** The saved customer ID, without asking Paddle. */
    public function known(int $clientId): ?object
    {
        return $this->customers->find($clientId);
    }

    /**
     * Saved cards may only be shown to a person who surely owns the email: it is
     * verified in WHMCS, or this module made the Paddle customer. Otherwise
     * somebody could register here with another person's email and see their cards.
     */
    public function maySeeSavedCards(int $clientId): bool
    {
        $row = $this->customers->find($clientId);

        return $row !== null && ((bool) $row->made_here || ClientDetails::load($clientId)->emailVerified);
    }

    /** Save what the customer entered in Paddle's window, so the next payment uses it again. */
    public function learnFrom(int $clientId, array $transaction): void
    {
        $row = $this->customers->find($clientId);

        if ($row === null || $row->customer_id !== ($transaction['customer_id'] ?? null)) {
            return;
        }

        $learned = [];

        if ($row->address_id === null && !empty($transaction['address_id'])) {
            $learned['address_id']   = $transaction['address_id'];
            $learned['address_hash'] = ClientDetails::hash(ClientDetails::load($clientId)->address);
        }

        // For example a VAT number typed at the checkout.
        if ($row->business_id === null && !empty($transaction['business_id'])) {
            $learned['business_id']   = $transaction['business_id'];
            $learned['business_hash'] = '';
        }

        if ($learned !== []) {
            $this->customers->save($clientId, $learned);
        }
    }

    private function sync(ClientDetails $client): array
    {
        $row = $this->customers->find($client->id);

        if ($row === null) {
            $this->create($client);
        } elseif ($row->customer_hash !== ClientDetails::hash($client->person)) {
            $this->updatePerson($client, $row);
        }

        $row      = $this->customers->find($client->id);
        $address  = $this->syncAddress($client, $row);
        $business = $this->syncBusiness($client, $row);

        return ['customer' => $row->customer_id, 'address' => $address, 'business' => $business];
    }

    private function create(ClientDetails $client): void
    {
        try {
            $made = $this->api->call('POST', '/customers', $client->person + [
                'custom_data' => ['whmcs_client_id' => (string) $client->id],
            ])['data'];
            $this->saveCustomer($client, (string) $made['id'], true);
        } catch (ApiException $e) {
            if ($e->errorCode !== 'customer_already_exists') {
                throw $e;
            }

            $this->adopt($client);
        }
    }

    private function updatePerson(ClientDetails $client, object $row): void
    {
        try {
            $this->api->call('PATCH', '/customers/' . $row->customer_id, $client->person);
            $this->customers->save($client->id, ['customer_hash' => ClientDetails::hash($client->person)]);
        } catch (ApiException $e) {
            if ($e->errorCode !== 'customer_already_exists') {
                throw $e;
            }

            // The new email has a customer of its own in Paddle.
            $this->adopt($client);
        }
    }

    /** Use the customer that Paddle already has for this email. */
    private function adopt(ClientDetails $client): void
    {
        $email = $client->person['email'];
        $found = $this->api->call(
            'GET',
            '/customers?status=active,archived&email=' . rawurlencode($email)
        )['data'];

        foreach ($found as $customer) {
            if (strcasecmp((string) $customer['email'], $email) !== 0) {
                continue;
            }

            if (($customer['status'] ?? '') === 'archived') {
                $this->api->call('PATCH', '/customers/' . $customer['id'], ['status' => 'active']);
            }

            $this->saveCustomer($client, (string) $customer['id'], false);

            return;
        }

        throw new \RuntimeException('Paddle has a customer with this email, but does not return it.');
    }

    private function saveCustomer(ClientDetails $client, string $customerId, bool $madeHere): void
    {
        $this->customers->save($client->id, [
            'customer_id'   => $customerId,
            'customer_hash' => ClientDetails::hash($client->person),
            'made_here'     => $madeHere,
            'address_id'    => null,
            'address_hash'  => null,
            'business_id'   => null,
            'business_hash' => null,
        ]);
    }

    private function syncAddress(ClientDetails $client, object $row): ?string
    {
        $hash = ClientDetails::hash($client->address);

        if ($row->address_id !== null && $row->address_hash === $hash) {
            return $row->address_id;
        }

        $path = '/customers/' . $row->customer_id . '/addresses';

        try {
            if ($row->address_id !== null) {
                $id = (string) $this->api->call('PATCH', $path . '/' . $row->address_id, $client->address)['data']['id'];
            } else {
                $id = $this->matchingAddress($client, $row, $path)
                    ?? (string) $this->api->call('POST', $path, $client->address)['data']['id'];
            }
        } catch (ApiException $e) {
            if ($e->isStaleReference()) {
                throw $e;
            }

            // Paddle doesn't accept this address, for example a postcode that
            // doesn't exist. Without an address its window asks the customer.
            $this->logger->activity('the address of the client was not accepted: ' . $e->getMessage(), $client->id);
            $this->customers->save($client->id, ['address_id' => null, 'address_hash' => null]);

            return null;
        }

        $this->customers->save($client->id, ['address_id' => $id, 'address_hash' => $hash]);

        return $id;
    }

    /** A customer who was in Paddle before can have the same address there already. */
    private function matchingAddress(ClientDetails $client, object $row, string $path): ?string
    {
        if ((bool) $row->made_here) {
            return null;
        }

        $simple = static fn (array $address): string => implode('|', array_map(
            static fn (string $key): string => mb_strtolower(trim((string) ($address[$key] ?? ''))),
            array_keys($client->address)
        ));

        foreach ($this->api->call('GET', $path . '?status=active&per_page=200')['data'] as $address) {
            if ($simple($address) === $simple($client->address)) {
                return (string) $address['id'];
            }
        }

        return null;
    }

    private function syncBusiness(ClientDetails $client, object $row): ?string
    {
        // Without a company in WHMCS, keep a business that was entered at the checkout.
        if ($client->business === null) {
            return $row->business_hash === '' ? $row->business_id : null;
        }

        $hash = ClientDetails::hash($client->business);

        if ($row->business_id !== null && $row->business_hash === $hash) {
            return $row->business_id;
        }

        $path = '/customers/' . $row->customer_id . '/businesses';

        try {
            $id = (string) ($row->business_id !== null
                ? $this->api->call('PATCH', $path . '/' . $row->business_id, $client->business)
                : $this->api->call('POST', $path, $client->business))['data']['id'];
        } catch (ApiException $e) {
            if ($e->isStaleReference()) {
                throw $e;
            }

            $this->logger->activity('the company or tax ID of the client was not accepted: ' . $e->getMessage(), $client->id);

            return null;
        }

        $this->customers->save($client->id, ['business_id' => $id, 'business_hash' => $hash]);

        return $id;
    }
}
