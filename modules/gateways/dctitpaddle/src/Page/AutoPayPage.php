<?php

declare(strict_types=1);

namespace DCTIT\Paddle\Page;

use DCTIT\Paddle\Invoice\PayButton;
use DCTIT\Paddle\Module;
use DCTIT\Paddle\Support\Lang;

/** The client area page of the module: automatic payments and saved cards. */
final class AutoPayPage
{
    /** From the theme's folder, because WHMCS looks for templates there. */
    private const TEMPLATES = '../../modules/gateways/dctitpaddle/templates/';

    private static string $url = '';

    public static function show(): void
    {
        $module    = Module::boot();
        self::$url = $module->settings->pageUrl();

        if (!$module->settings->isActive()) {
            header('Location: ' . $module->settings->systemUrl() . 'clientarea.php', true, 302);
            exit;
        }

        $content = self::content($module);
        $page    = new \WHMCS\ClientArea();
        $page->setPageTitle($content['title']);
        $page->addToBreadCrumb('index.php', \Lang::trans('globalsystemname'));
        $page->addToBreadCrumb('clientarea.php', \Lang::trans('clientareatitle'));
        $page->addToBreadCrumb(self::$url, $content['title']);
        $page->initPage();

        if ($content['login']) {
            $page->requireLogin();
        }

        foreach ($content['vars'] as $name => $value) {
            $page->assign($name, $value);
        }

        $page->setTemplate(self::TEMPLATES . $content['template']);
        $page->output();
    }

    private static function content(Module $module): array
    {

        // A payment link, also from Paddle's own emails. The ID in it is the
        // key: Paddle opens the window, and nothing from WHMCS is shown.
        if (preg_match('/^txn_[a-z\d]{26}$/', (string) ($_GET['_ptxn'] ?? '')) === 1) {
            return self::page(Lang::get('payment_title'), 'pay', false, [
                'clientToken' => json_encode($module->settings->clientToken()),
                'sandbox'     => $module->settings->isSandbox(),
                'text'        => Lang::get('payment_opening'),
                'home'        => json_encode($module->settings->systemUrl() . 'clientarea.php'),
            ]);
        }

        $clientId = self::clientId();

        if ($clientId === 0) {
            // Not logged in: WHMCS shows its login page.
            return self::page(Lang::get('autopay_title'), 'list', true, []);
        }

        // Another user of this account, who may not see invoices.
        if (function_exists('checkContactPermission') && !checkContactPermission('invoices', true)) {
            return self::page(Lang::get('autopay_title'), 'list', true, [
                'text' => Lang::all(), 'error' => Lang::get('no_permission'), 'notice' => '', 'subscriptions' => [],
                'cards' => [], 'data' => '{}', 'scripts' => '', 'action' => self::$url,
            ]);
        }

        if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
            self::act($module, $clientId);
        }

        $id = (string) ($_GET['off'] ?? '');

        if ($id !== '' && $module->subscriptions->ownedBy($id, $clientId) !== null) {
            $one = array_values(array_filter(
                $module->subscriptions->listFor($clientId),
                static fn (array $sub): bool => $sub['id'] === $id
            ))[0];

            return self::page(Lang::get('off_title'), 'off', true, [
                'text' => Lang::all(), 'one' => $one, 'action' => self::$url, 'formToken' => generate_token('form'),
            ]);
        }

        return self::overview($module, $clientId);
    }

    private static function overview(Module $module, int $clientId): array
    {
        $error = (string) ($_GET['error'] ?? '') !== '' ? Lang::get('could_not_change') : '';

        try {
            $cards = $module->savedCards->listFor($clientId);
        } catch (\Throwable $e) {
            $module->logger->activity('the saved cards could not be read: ' . $e->getMessage(), $clientId);
            $cards = [];
            $error = Lang::get('cards_not_read');
        }

        $done = (string) ($_GET['done'] ?? '');

        return self::page(Lang::get('autopay_title'), 'list', true, [
            'text'          => Lang::all(),
            'subscriptions' => $module->subscriptions->listFor($clientId),
            'cards'         => $cards,
            'notice'        => in_array($done, ['off', 'card', 'removed'], true) ? Lang::get('done_' . $done) : '',
            'error'         => $error,
            'action'        => self::$url,
            'formToken'     => generate_token('form'),
            'data'          => json_encode([
                'token'   => $module->settings->clientToken(),
                'sandbox' => $module->settings->isSandbox(),
                'action'  => self::$url,
                'failed'  => Lang::get('try_again'),
            ], JSON_UNESCAPED_SLASHES),
            'scripts'       => PayButton::scriptTags($module->settings->systemUrl(), 'autopay.js'),
        ]);
    }

    private static function act(Module $module, int $clientId): never
    {
        check_token();
        session_write_close();

        $action = (string) ($_POST['action'] ?? '');
        $id     = (string) ($_POST['id'] ?? '');

        try {
            if ($action === 'remove') {
                self::go($module->savedCards->remove($clientId, $id) ? 'done=removed' : 'error=1');
            }

            if ($module->subscriptions->ownedBy($id, $clientId) === null) {
                self::go('error=1');
            }

            switch ($action) {
                case 'off':
                    self::go($module->subscriptions->cancel($id, 'turned off by the client') ? 'done=off' : 'error=1');
                    // no break: go() ends the request
                case 'card':
                    self::json(['transactionId' => $module->subscriptions->cardTransaction($id)]);
                    // no break
                case 'card-done':
                    $payment = $module->api->call('GET', '/transactions/' . self::transaction())['data'];

                    if (($payment['subscription_id'] ?? '') === $id) {
                        $module->payments->settle((string) $payment['id'], $payment);
                    }

                    self::json([]);
                    // no break
                default:
                    self::go('error=1');
            }
        } catch (\Throwable $e) {
            $module->logger->activity('automatic payments page, ' . $action . ': ' . $e->getMessage(), $clientId);
            str_starts_with($action, 'card') ? self::json(['message' => Lang::get('try_again')]) : self::go('error=1');
        }
    }

    private static function transaction(): string
    {
        $id = (string) ($_POST['transaction'] ?? '');

        return preg_match('/^txn_[a-z\d]{26}$/', $id) === 1 ? $id : throw new \InvalidArgumentException('No payment ID.');
    }

    private static function clientId(): int
    {
        return (int) ((new \WHMCS\Authentication\CurrentUser())->client()->id ?? 0);
    }

    private static function go(string $query): never
    {
        header('Location: ' . self::$url . '?' . $query, true, 303);
        exit;
    }

    private static function json(array $data): never
    {
        while (ob_get_level() > 0) {
            ob_end_clean();
        }

        header('Content-Type: application/json');
        header('Cache-Control: no-store');
        echo json_encode((object) $data, JSON_UNESCAPED_SLASHES);
        exit;
    }

    private static function page(string $title, string $template, bool $login, array $vars): array
    {
        return [
            'title'    => $title,
            'template' => $template,
            'login'    => $login,
            'vars'     => $vars,
        ];
    }
}
