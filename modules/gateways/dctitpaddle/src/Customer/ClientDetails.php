<?php

declare(strict_types=1);

namespace DCTIT\Paddle\Customer;

use WHMCS\Database\Capsule;

/** A WHMCS client, written the way Paddle wants it. */
final class ClientDetails
{
    private function __construct(
        public readonly int $id,
        public readonly array $person,
        public readonly array $address,
        public readonly ?array $business,
        public readonly bool $emailVerified,
    ) {
    }

    public static function load(int $clientId): self
    {
        $row = Capsule::table('tblclients')->where('id', $clientId)->first();

        if ($row === null) {
            throw new \RuntimeException('Client ' . $clientId . ' does not exist.');
        }

        // WHMCS saves some characters as HTML, for example the apostrophe in O&#039;Brien.
        $text = static fn (?string $value): ?string =>
            ($clean = trim(html_entity_decode((string) $value, ENT_QUOTES, 'UTF-8'))) === '' ? null : $clean;

        $company = $text($row->companyname);
        $taxId   = $text($row->tax_id ?? null);

        return new self(
            id: (int) $row->id,
            person: [
                'email' => (string) $text($row->email),
                'name'  => $text($row->firstname . ' ' . $row->lastname),
            ],
            address: [
                'country_code' => strtoupper((string) $text($row->country)),
                'postal_code'  => $text($row->postcode),
                'region'       => $text($row->state),
                'city'         => $text($row->city),
                'first_line'   => $text($row->address1),
                'second_line'  => $text($row->address2),
            ],
            business: $company !== null && $taxId !== null
                ? ['name' => $company, 'tax_identifier' => $taxId]
                : null,
            emailVerified: self::verified((int) $row->id, (string) $row->email),
        );
    }

    /** WHMCS verifies the email of the user who logs in, which can be another one than the client's. */
    private static function verified(int $clientId, string $email): bool
    {
        return Capsule::table('tblusers')
            ->join('tblusers_clients', 'tblusers_clients.auth_user_id', '=', 'tblusers.id')
            ->where('tblusers_clients.client_id', $clientId)
            ->where('tblusers.email', $email)
            ->whereNotNull('tblusers.email_verified_at')
            ->exists();
    }

    public static function hash(?array $values): string
    {
        return $values === null ? '' : sha1((string) json_encode($values));
    }
}
