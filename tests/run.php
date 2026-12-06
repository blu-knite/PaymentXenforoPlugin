<?php
/**
 * Standalone checks for pure membership logic: catalogue validation, money maths,
 * Stripe webhook signatures and webhook parsing. Run: php tests/run.php
 * Does not need a XenForo install; XF classes are stubbed below.
 */
namespace XF {
    class App {
        public $opts;
        public function __construct($opts = []) { $this->opts = (object)$opts; }
        public function options() { return $this->opts; }
    }
}
namespace {
    class XFStub { public static function logError($m) { echo "  [logged] $m\n"; } }
    class_alias('XFStub', 'XF');
}
namespace TargetCS\CommunityDonate\Service {
    // Real Catalogue class, loaded from the add-on. Only validate() is exercised here.
}
namespace {
    require __DIR__ . '/../Service/Catalogue.php';
    require __DIR__ . '/../Service/PayPal.php';
    require __DIR__ . '/../Gateway/GatewayInterface.php';
    require __DIR__ . '/../Gateway/PayPalGateway.php';
    require __DIR__ . '/../Gateway/StripeGateway.php';

    use TargetCS\CommunityDonate\Service\Catalogue;
    use TargetCS\CommunityDonate\Gateway\PayPalGateway;
    use TargetCS\CommunityDonate\Gateway\StripeGateway;

    $pass = 0; $fail = 0;
    function check($name, $cond) {
        global $pass, $fail;
        if ($cond) { $pass++; echo "PASS $name\n"; } else { $fail++; echo "FAIL $name\n"; }
    }
    function throwsRt($fn) {
        try { $fn(); return false; } catch (\RuntimeException $e) { return true; }
    }

    $ref = new \ReflectionClass(Catalogue::class);
    $cat = $ref->newInstanceWithoutConstructor();
    $validate = function ($json) use ($cat) { return $cat->validate($json); };

    $real = json_decode(file_get_contents(__DIR__ . '/../_data/membership_packages.json'), true);
    $norm = $validate($real);
    check('repo catalogue validates', $norm['currency'] === 'USD' && count($norm['packages']) === 3);
    check('VIP monthly is 100 cents', $norm['packages'][0]['plans'][0]['price_minor'] === 100);
    check('VIP 3 months is 250 cents', $norm['packages'][0]['plans'][1]['price_minor'] === 250);
    check('VIP lifetime is 1000 cents', $norm['packages'][0]['plans'][2]['price_minor'] === 1000);
    check('lifetime duration is null', $norm['packages'][0]['plans'][2]['duration_days'] === null);
    check('VIP Gold enabled with same prices', $norm['packages'][1]['enabled'] === true && $norm['packages'][1]['plans'][1]['price_minor'] === 250 && $norm['packages'][1]['plans'][2]['price_minor'] === 1000);
    check('Premium enabled with same prices', $norm['packages'][2]['enabled'] === true && $norm['packages'][2]['plans'][0]['price_minor'] === 100);
    check('nine plans configured in total', count($norm['packages'][0]['plans']) + count($norm['packages'][1]['plans']) + count($norm['packages'][2]['plans']) === 9);

    $base = function ($plan) { return ['currency' => 'USD', 'packages' => [['id' => 'vip', 'name' => 'VIP', 'enabled' => true, 'plans' => [$plan]]]]; };
    $p = ['id' => 'x_one', 'name' => 'One', 'duration_days' => 30, 'price' => '1.00', 'enabled' => true];

    check('EUR rejected', throwsRt(function () use ($validate, $base, $p) { $c = $base($p); $c['currency'] = 'EUR'; $validate($c); }));
    check('price below 1.00 rejected', throwsRt(function () use ($validate, $base, $p) { $c = $base($p); $c['packages'][0]['plans'][0]['price'] = '0.50'; $validate($c); }));
    check('three decimal price rejected', throwsRt(function () use ($validate, $base, $p) { $c = $base($p); $c['packages'][0]['plans'][0]['price'] = '1.999'; $validate($c); }));
    check('non-numeric price rejected', throwsRt(function () use ($validate, $base, $p) { $c = $base($p); $c['packages'][0]['plans'][0]['price'] = '$2'; $validate($c); }));
    check('duplicate plan id rejected', throwsRt(function () use ($validate) {
        $validate(['currency' => 'USD', 'packages' => [
            ['id' => 'a1', 'name' => 'A', 'enabled' => true, 'plans' => [['id' => 'dup_one', 'name' => 'x', 'duration_days' => 30, 'price' => '1.00', 'enabled' => true]]],
            ['id' => 'b1', 'name' => 'B', 'enabled' => true, 'plans' => [['id' => 'dup_one', 'name' => 'y', 'duration_days' => 30, 'price' => '2.00', 'enabled' => true]]]
        ]]);
    }));
    check('bad duration rejected', throwsRt(function () use ($validate, $base, $p) { $c = $base($p); $c['packages'][0]['plans'][0]['duration_days'] = -5; $validate($c); }));
    check('null json rejected', throwsRt(function () use ($validate) { $validate(null); }));

    // Money helpers
    check('minorToDecimal 250 -> 2.50', PayPalGateway::minorToDecimal(250) === '2.50');
    check('minorToDecimal 1000 -> 10.00', PayPalGateway::minorToDecimal(1000) === '10.00');
    check('decimalToMinor "10.00" -> 1000', PayPalGateway::decimalToMinor('10.00') === 1000);
    check('decimalToMinor "2.5" -> 250', PayPalGateway::decimalToMinor('2.5') === 250);

    // Stripe signature
    $secret = 'whsec_testsecret';
    $app = new \XF\App(['targetCsDonateStripeSecretKey' => 'sk_test_x', 'targetCsDonateStripeWebhookSecret' => $secret]);
    $stripe = new StripeGateway($app);
    $body = json_encode(['id' => 'evt_1', 'type' => 'checkout.session.completed', 'data' => ['object' => [
        'id' => 'cs_test_1', 'payment_status' => 'paid', 'client_reference_id' => 'MABCDEF123456',
        'metadata' => ['order_ref' => 'MABCDEF123456'], 'amount_total' => 250, 'currency' => 'usd', 'payment_intent' => 'pi_1'
    ]]]);

    $t = (string)time();
    $sig = hash_hmac('sha256', $t . '.' . $body, $secret);
    check('stripe valid signature accepted', $stripe->verifyWebhook($body, ['stripe-signature' => "t=$t,v1=$sig"]));
    check('stripe tampered body rejected', !$stripe->verifyWebhook($body . ' ', ['stripe-signature' => "t=$t,v1=$sig"]));
    check('stripe wrong secret rejected', !(new StripeGateway(new \XF\App(['targetCsDonateStripeWebhookSecret' => 'whsec_other'])))->verifyWebhook($body, ['stripe-signature' => "t=$t,v1=$sig"]));
    $old = (string)(time() - 3600);
    $oldSig = hash_hmac('sha256', $old . '.' . $body, $secret);
    check('stripe stale timestamp rejected', !$stripe->verifyWebhook($body, ['stripe-signature' => "t=$old,v1=$oldSig"]));
    check('stripe missing header rejected', !$stripe->verifyWebhook($body, []));

    $ev = $stripe->parseWebhook($body);
    check('stripe paid event parsed', $ev && $ev['result'] === 'paid' && $ev['amount_minor'] === 250 && $ev['currency'] === 'USD' && $ev['order_ref'] === 'MABCDEF123456');

    $unpaid = json_encode(['id' => 'evt_2', 'type' => 'checkout.session.completed', 'data' => ['object' => ['id' => 'cs_2', 'payment_status' => 'unpaid']]]);
    check('stripe unpaid session is ignored', $stripe->parseWebhook($unpaid) === null);

    // PayPal parse
    $pp = new PayPalGateway($app);
    $ppBody = json_encode(['id' => 'WH-1', 'event_type' => 'PAYMENT.CAPTURE.COMPLETED', 'resource' => [
        'id' => 'CAP1', 'custom_id' => 'MABCDEF123456', 'amount' => ['value' => '2.50', 'currency_code' => 'USD'],
        'supplementary_data' => ['related_ids' => ['order_id' => 'ORDER1']]]]);
    $pev = $pp->parseWebhook($ppBody);
    check('paypal capture completed parsed as paid', $pev && $pev['result'] === 'paid' && $pev['amount_minor'] === 250 && $pev['provider_order_id'] === 'ORDER1');
    check('paypal unknown event ignored', $pp->parseWebhook(json_encode(['id' => 'WH-2', 'event_type' => 'BILLING.FOO', 'resource' => []])) === null);

    echo "\n$pass passed, $fail failed\n";
    exit($fail ? 1 : 0);
}
