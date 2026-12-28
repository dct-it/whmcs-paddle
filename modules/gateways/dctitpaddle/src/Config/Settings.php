<?php

declare(strict_types=1);

namespace DCTIT\Paddle\Config;

/** The gateway's settings, as saved in WHMCS. */
final class Settings
{
    public const GATEWAY = 'dctitpaddle';

    /** Paddle is only offered for USD. BDT has its own payment methods. */
    public const CURRENCY = 'USD';

    public function __construct(private readonly array $params)
    {
    }

    public static function load(): self
    {
        if (!function_exists('getGatewayVariables')) {
            require_once ROOTDIR . '/includes/gatewayfunctions.php';
        }

        $params = getGatewayVariables(self::GATEWAY);

        return new self(is_array($params) ? $params : []);
    }

    private function text(string $key): string
    {
        return trim((string) ($this->params[$key] ?? ''));
    }

    public function isActive(): bool
    {
        return $this->text('type') !== '';
    }

    public function isSandbox(): bool
    {
        return $this->text('environment') !== 'production';
    }

    /** Paddle IDs of the sandbox mean nothing on live, so every saved ID has this next to it. */
    public function environment(): string
    {
        return $this->isSandbox() ? 'sandbox' : 'production';
    }

    public function apiBase(): string
    {
        return $this->isSandbox() ? 'https://sandbox-api.paddle.com' : 'https://api.paddle.com';
    }

    public function dashboardUrl(string $path): string
    {
        return ($this->isSandbox() ? 'https://sandbox-vendors.paddle.com/' : 'https://vendors.paddle.com/') . $path;
    }

    public function apiKey(): string
    {
        return $this->text('api_key');
    }

    public function clientToken(): string
    {
        return $this->text('client_side_token');
    }

    public function webhookSecret(): string
    {
        return $this->text('webhook_secret');
    }

    public function autoPayEnabled(): bool
    {
        return $this->text('auto_pay') === 'on';
    }

    public function savedCardsEnabled(): bool
    {
        return $this->text('saved_cards') === 'on';
    }

    public function debugLogging(): bool
    {
        return $this->text('debug_logging') === 'on';
    }

    public function systemUrl(): string
    {
        return rtrim($this->text('systemurl'), '/') . '/';
    }

    public function callbackUrl(): string
    {
        return $this->systemUrl() . 'modules/gateways/callback/' . self::GATEWAY . '.php';
    }

    public function pageUrl(): string
    {
        return $this->systemUrl() . 'modules/gateways/' . self::GATEWAY . '/autopay.php';
    }
}
