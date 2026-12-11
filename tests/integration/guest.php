<?php
/*
 * This file is part of the PayPal Payment plugin for Shopclass.
 * Copyright (c) 2026 Navjot Tomer (Mindstellar) and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * The return and cancel pages for a guest order and for an account order, against core's real
 * billing layer and a scratch database, with PayPal faked. On a core before guest orders only the
 * account part runs.
 *
 * Needs core's scratch MySQL (see core's tests/lib/scratchdb.php). Usage:
 *   SHOPCLASS_CORE=/path/to/core php tests/integration/guest.php
 */

$core = rtrim(getenv('SHOPCLASS_CORE') ?: dirname(__DIR__, 3) . '/shopclass', '/');
require_once $core . '/tests/lib/boot.php';
require_once $core . '/tests/lib/harness.php';
require_once $core . '/tests/lib/api-admin-kit.php';

$admin = api_admin_boot('osc_paypal_guest');

spl_autoload_register(static function (string $class): void {
    $prefix = 'mindstellar\\paypal\\';
    if (strncmp($class, $prefix, strlen($prefix)) === 0) {
        require __DIR__ . '/../../src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    }
});
require_once __DIR__ . '/../lib/fakes.php';

use mindstellar\billing\Billing;
use mindstellar\billing\Order;
use mindstellar\billing\OrderStore;
use mindstellar\billing\PaymentGatewayRegistry;
use mindstellar\paypal\CoreOrderStore;
use mindstellar\paypal\PayPalGateway;
use mindstellar\paypal\Plugin;

seed_locale($admin);
seed_currency($admin);
foreach (array('enabled_users' => '1', 'language' => 'en_US', 'currency' => 'USD', 'billing_currency' => 'USD', 'rewriteEnabled' => '0') as $k => $v) {
    osc_set_preference($k, $v, 'osclass', 'STRING');
}
osc_set_preference(Billing::PREF_ENABLED, '1', Billing::PREF_GROUP, 'BOOLEAN');
scratchdb_forget_cache();
osc_reset_preferences();

$http                = new FakeHttp();
$store               = new CoreOrderStore();
$gateway             = new FakeGateway(fake_config(), $http, $store, new MemoryCache());
$GLOBALS['queued']   = array();
$GLOBALS['notified'] = array();
PaymentGatewayRegistry::getInstance()->register($gateway);

$tom = seed_user($admin, 'tom', 'tom@example.test');
$ann = seed_user($admin, 'ann', 'ann@example.test');

$guests = function_exists('osc_billing_can_view_order');
$goods  = static fn (int $userId): Order => OrderStore::create($userId, PayPalGateway::ID, 9_990_000, 'USD', 0, array(
    '_kind'  => 'goods',
    '_label' => 'Linen tee',
    '_buyer' => array('email' => $userId === 0 ? 'gail@example.test' : 'tom@example.test', 'name' => 'Gail', 'phone' => ''),
));
$status = static fn (Order $order): string => OrderStore::find($order->getId())->getStatus();
/** Sign in as $userId (0: signed out) and send `key` as a request parameter. */
$visit = static function (int $userId, string $key = ''): void {
    test_sign_in_user($userId > 0 ? User::getInstance()->findByPrimaryKey($userId) : null);
    $_GET     = $key === '' ? array() : array('key' => $key);
    $_REQUEST = $_GET;
    Params::init();
};
/** Start checkout as the buyer would; give back the return and cancel URLs PayPal was told. */
$checkout = static function (Order $order) use ($gateway, $http): array {
    if ($order->getUserId() === 0) {
        // The request that places a guest order may hand its key to the gateway.
        \mindstellar\billing\OrderLink::grant($order);
    }
    $http->on('POST', 'v2/checkout/orders', 201, pp_order($order, 'PAYER_ACTION_REQUIRED', null));
    $gateway->createCheckout($order);
    $context = $http->lastJson()['payment_source']['paypal']['experience_context'] ?? array();
    pp_lookup($http, $order);
    $http->on('POST', 'v2/checkout/orders/' . pp_order_id($order->getId()) . '/capture', 201, pp_order($order));

    return array((string) ($context['return_url'] ?? ''), (string) ($context['cancel_url'] ?? ''));
};
$keyOf = static function (string $url): string {
    parse_str((string) parse_url($url, PHP_URL_QUERY), $q);

    return (string) ($q['key'] ?? '');
};
$back   = static fn (Order $order): string => Plugin::returnTarget($gateway, $store, $order->getId(), pp_order_id($order->getId()));
$cancel = static fn (Order $order): string => Plugin::cancelTarget($gateway, $store, $order->getId(), pp_order_id($order->getId()));
$asked  = static fn (): int => count($http->calls());

harness_section('a guest order');

if (!$guests) {
    check('skipped: this core has no guest orders', true);
} else {
    $order = $goods(0);
    $other = $goods(0);
    [$return, $cancelUrl] = $checkout($order);
    $key = $keyOf($return);
    check('the return URL PayPal is given carries the order\'s key', $key !== '' && hash_equals(osc_billing_order_key($order->getId()), $key), $return);
    pin('and so does the cancel URL', $key, $keyOf($cancelUrl));
    pin('the gateway is offered to guests', true, $gateway instanceof \mindstellar\billing\GuestGateway);

    $calls = $asked();
    $visit(0);
    pin('a visitor with no key is sent to sign in', osc_user_login_url(), $back($order));
    pin('from the cancel page too', osc_user_login_url(), $cancel($order));
    $visit(0, \mindstellar\billing\OrderLink::key($other));
    pin('another guest order\'s key is refused', osc_billing_orders_url(), $back($order));
    pin('on the cancel page too', osc_billing_buy_url(), $cancel($order));
    $visit(0, substr($key, 0, -2) . (substr($key, -2) === 'AA' ? 'BB' : 'AA'));
    pin('a changed key is refused', osc_billing_orders_url(), $back($order));
    $visit($ann);
    pin('a signed-in user who is not the buyer is refused', osc_billing_orders_url(), $back($order));
    $cancel($order);
    pin('none of them asked PayPal or settled it', array($calls, Order::STATUS_PENDING), array($asked(), $status($order)));

    $visit(0, $key);
    $to = $back($order);
    pin('the buyer with the key pays', Order::STATUS_PAID, $status($order));
    pin('and goes back to the order\'s own page', osc_billing_order_return_url($order->getId()), $to);
    $visit(0, $keyOf($to));
    check('which opens with the key it carries', osc_billing_can_view_order($order->getId()));

    $gone = $goods(0);
    [$return] = $checkout($gone);
    $http->on('GET', 'v2/checkout/orders/' . pp_order_id($gone->getId()), 200, pp_order($gone, 'PAYER_ACTION_REQUIRED', null));
    $visit(0, $keyOf($return));
    $to = $cancel($gone);
    pin('a guest who cancels at PayPal closes the order', Order::STATUS_FAILED, $status($gone));
    pin('and goes back to the order\'s own page', osc_billing_order_return_url($gone->getId()), $to);
}

harness_section('an account order');

$mine = $goods($tom);
[$return, $cancelUrl] = $checkout($mine);
pin('the return and cancel URLs carry no key', array('', ''), array($keyOf($return), $keyOf($cancelUrl)));
$calls = $asked();
$visit(0);
pin('signed out, the buyer is sent to sign in', osc_user_login_url(), $back($mine));
$visit($ann);
pin('another user is refused', osc_billing_orders_url(), $back($mine));
if ($guests) {
    $guest = $goods(0);
    $visit($ann, \mindstellar\billing\OrderLink::key($guest));
    pin('so is another user holding a guest order\'s key', osc_billing_orders_url(), $back($mine));
}
pin('none of them asked PayPal', array($calls, Order::STATUS_PENDING), array($asked(), $status($mine)));
$visit($tom);
$to = $back($mine);
pin('the owner pays', Order::STATUS_PAID, $status($mine));
pin('and goes back as before', osc_billing_order_return_url($mine->getId()), $to);
pin('with no key on the way', '', $keyOf($to));

$left = $goods($tom);
$checkout($left);
$http->on('GET', 'v2/checkout/orders/' . pp_order_id($left->getId()), 200, pp_order($left, 'PAYER_ACTION_REQUIRED', null));
$to = $cancel($left);
pin('the owner who cancels closes the order', Order::STATUS_FAILED, $status($left));
pin('and goes to the buy page as before', osc_billing_buy_url(), $to);

exit(harness_result());
