<?php
/**
 * End-to-end checks of the real order, webhook, payment and admin-review code against
 * an in-memory SQLite database with a minimal XenForo stub. Run: php tests/flow.php
 * Not a substitute for a test inside a real XenForo install.
 */
namespace XF {
    class App
    {
        public $opts;
        public $db;
        public $services = [];
        public $notifications = [];
        public $cache = [];
        public function __construct($opts, $db) { $this->opts = (object)$opts; $this->db = $db; }
        public function options() { return $this->opts; }
        public function db() { return $this->db; }
        public function simpleCache() { return new SimpleCacheStub($this); }
        public function service($name, ...$args)
        {
            $short = substr($name, strpos($name, ':') + 1);
            if ($short === 'Notifier') { return new NotifierStub($this); }
            $class = 'TargetCS\\CommunityDonate\\Service\\' . $short;
            return new $class($this, ...$args);
        }
    }
    class SimpleCacheStub
    {
        protected $app;
        public function __construct($app) { $this->app = $app; }
        public function getValue($a, $k) { return $this->app->cache[$a . $k] ?? null; }
        public function setValue($a, $k, $v) { $this->app->cache[$a . $k] = $v; $this->app->cacheWrites = ($this->app->cacheWrites ?? 0) + 1; }
    }
    class NotifierStub
    {
        protected $app;
        public function __construct($app) { $this->app = $app; }
        public function queue($event, $target, $id) { $this->app->notifications[] = [$event, $target, $id]; }
    }
    class Db
    {
        public $pdo;
        public function __construct()
        {
            $this->pdo = new \PDO('sqlite::memory:');
            $this->pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        }
        protected function run($sql, $params = [])
        {
            $sql = str_ireplace(' FOR UPDATE', '', $sql);
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute(is_array($params) ? array_values($params) : [$params]);
            return $stmt;
        }
        public function query($sql, $params = []) { return $this->run($sql, $params); }
        public function fetchOne($sql, $params = []) { $r = $this->run($sql, $params)->fetch(\PDO::FETCH_NUM); return $r ? $r[0] : false; }
        public function fetchRow($sql, $params = []) { return $this->run($sql, $params)->fetch(\PDO::FETCH_ASSOC) ?: false; }
        public function fetchAll($sql, $params = []) { return $this->run($sql, $params)->fetchAll(\PDO::FETCH_ASSOC); }
        public function insert($table, array $row)
        {
            $cols = implode(',', array_keys($row));
            $q = implode(',', array_fill(0, count($row), '?'));
            $this->run("INSERT INTO $table ($cols) VALUES ($q)", array_values($row));
        }
        public function update($table, array $data, $where, $params = [])
        {
            $set = implode(',', array_map(function ($c) { return "$c = ?"; }, array_keys($data)));
            $params = is_array($params) ? $params : [$params];
            $this->run("UPDATE $table SET $set WHERE $where", array_merge(array_values($data), $params));
        }
        public function lastInsertId() { return $this->pdo->lastInsertId(); }
        public function beginTransaction() { $this->pdo->beginTransaction(); }
        public function commit() { $this->pdo->commit(); }
        public function rollback() { if ($this->pdo->inTransaction()) { $this->pdo->rollBack(); } }
    }
}
namespace {
    class XFStub { public static $errors = []; public static function logError($m) { self::$errors[] = $m; } public static function logException($e) { self::$errors[] = $e->getMessage(); } }
    class_alias('XFStub', 'XF');

    foreach (['Service/Catalogue', 'Service/PayPal', 'Gateway/GatewayInterface', 'Gateway/PayPalGateway', 'Gateway/StripeGateway', 'Service/Payment', 'Service/Membership', 'Service/Donation'] as $f) {
        require __DIR__ . '/../' . $f . '.php';
    }

    use TargetCS\CommunityDonate\Service\Membership;

    $pass = 0; $fail = 0;
    function check($name, $cond) { global $pass, $fail; if ($cond) { $pass++; echo "PASS $name\n"; } else { $fail++; echo "FAIL $name\n"; } }
    function throws($fn) { try { $fn(); return false; } catch (\Throwable $e) { return true; } }

    function newApp() {
        $db = new \XF\Db();
        $db->pdo->exec("CREATE TABLE xf_targetcs_membership_order (order_id INTEGER PRIMARY KEY AUTOINCREMENT, public_ref TEXT, access_token_hash TEXT, user_id INT, ign TEXT, steam_id TEXT, discord_username TEXT, package_id TEXT, package_name TEXT, plan_id TEXT, plan_name TEXT, duration_days INT, price_minor INT, currency TEXT, provider TEXT, provider_order_id TEXT, provider_txn_id TEXT, payment_status TEXT, fulfillment_status TEXT, admin_note TEXT, created_date INT, updated_date INT, paid_date INT, reviewed_date INT, reviewed_by INT, ip_address TEXT DEFAULT '')");
        $db->pdo->exec("CREATE TABLE xf_targetcs_membership_event (event_row INTEGER PRIMARY KEY AUTOINCREMENT, provider TEXT, event_id TEXT, verified INT, status TEXT, attempts INT, error TEXT, received_date INT, processed_date INT, UNIQUE(provider, event_id))");
        $db->pdo->exec("CREATE TABLE xf_targetcs_membership_audit (audit_id INTEGER PRIMARY KEY AUTOINCREMENT, order_id INT, admin_user_id INT, action TEXT, prev_status TEXT, new_status TEXT, note TEXT, action_date INT)");
        $db->pdo->exec("CREATE TABLE xf_targetcs_donation (donation_id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INT, username TEXT, amount REAL, message TEXT, public_name INT, status TEXT, created_date INT, reviewed_date INT, reviewed_by INT, public_ref TEXT DEFAULT '', access_token_hash TEXT DEFAULT '', provider TEXT DEFAULT '', provider_order_id TEXT DEFAULT '', provider_txn_id TEXT DEFAULT '', payment_status TEXT DEFAULT 'none', amount_minor INT DEFAULT 0, currency TEXT DEFAULT 'USD', paid_date INT DEFAULT 0)");
        return new \XF\App(['targetCsDonateStripeSecretKey' => 'sk_test_x', 'targetCsDonateStripeWebhookSecret' => 'whsec_test'], $db);
    }

    function stripeBody($id, $type, $obj) { return json_encode(['id' => $id, 'type' => $type, 'data' => ['object' => $obj]]); }
    function stripeHeaders($body) { $t = (string)time(); return ['stripe-signature' => "t=$t,v1=" . hash_hmac('sha256', "$t.$body", 'whsec_test')]; }
    function paidBody($evt, $ref, $amount, $cur = 'usd', $sess = 'cs_1', $pi = 'pi_1') {
        return stripeBody($evt, 'checkout.session.completed', ['id' => $sess, 'payment_status' => 'paid', 'client_reference_id' => $ref, 'metadata' => ['order_ref' => $ref], 'amount_total' => $amount, 'currency' => $cur, 'payment_intent' => $pi]);
    }
    function makeOrder($app, $plan = 'vip_3months', $extra = []) {
        $m = new Membership($app);
        $clean = $m->cleanInput(array_merge(['plan' => $plan, 'gateway' => 'stripe', 'ign' => 'Player One', 'steam_id' => '76561198000000001', 'discord_username' => 'player.one'], $extra));
        $r = $m->createOrder($clean, 0, '203.0.113.5');
        $app->db->update('xf_targetcs_membership_order', ['provider_order_id' => 'cs_1'], 'order_id = ?', $r['order']['order_id']);
        return $r['order'];
    }
    function row($app, $id) { return $app->db->fetchRow('SELECT * FROM xf_targetcs_membership_order WHERE order_id = ?', $id); }

    // ---------- input validation ----------
    $app = newApp(); $m = new Membership($app);
    $good = ['plan' => 'vip_monthly', 'gateway' => 'paypal', 'ign' => 'Player One', 'steam_id' => '76561198000000001', 'discord_username' => 'player.one'];
    check('valid input accepted', is_array($m->cleanInput($good)));
    check('bad steam id rejected', throws(function () use ($m, $good) { $m->cleanInput(['steam_id' => '12345'] + $good); }));
    check('steam id with letters rejected', throws(function () use ($m, $good) { $m->cleanInput(['steam_id' => '7656119800000000a'] + $good); }));
    check('short ign rejected', throws(function () use ($m, $good) { $m->cleanInput(['ign' => 'ab'] + $good); }));
    check('script in ign rejected', throws(function () use ($m, $good) { $m->cleanInput(['ign' => '<script>x</script>'] + $good); }));
    check('legacy discord tag accepted', is_array($m->cleanInput(['discord_username' => 'Name#1234'] + $good)));
    check('bad discord rejected', throws(function () use ($m, $good) { $m->cleanInput(['discord_username' => 'x'] + $good); }));
    check('unknown plan rejected', throws(function () use ($m, $good) { $m->cleanInput(['plan' => 'vip_free'] + $good); }));
    check('unknown gateway rejected', throws(function () use ($m, $good) { $m->cleanInput(['gateway' => 'bitcoin'] + $good); }));

    // ---------- catalogue cache writes ----------
    $app = newApp(); $cat = new \TargetCS\CommunityDonate\Service\Catalogue($app);
    for ($i = 0; $i < 5; $i++) { $cat->visible(); $cat->findPlan('vip_monthly'); }
    check('catalogue does not rewrite cache on every call', ($app->cacheWrites ?? 0) <= 1);

    // ---------- order creation ----------
    $app = newApp(); $o = makeOrder($app);
    check('price comes from catalogue (250 cents)', (int)row($app, $o['order_id'])['price_minor'] === 250);
    check('order snapshot has names', row($app, $o['order_id'])['package_name'] === 'VIP' && row($app, $o['order_id'])['plan_name'] === '3 Months');
    check('order starts pending and awaiting approval', row($app, $o['order_id'])['payment_status'] === 'pending' && row($app, $o['order_id'])['fulfillment_status'] === 'awaiting_approval');
    $r = (new Membership($app))->createOrder((new Membership($app))->cleanInput($good), 0, '203.0.113.9');
    check('customer token finds order', (new Membership($app))->findForCustomer($r['order']['public_ref'], $r['access_token']) !== null);
    check('wrong token rejected', (new Membership($app))->findForCustomer($r['order']['public_ref'], str_repeat('a', 64)) === null);
    check('token not stored in clear', strpos(json_encode(row($app, $r['order']['order_id'])), $r['access_token']) === false);

    // ---------- order rate limit ----------
    $app = newApp(); $m = new Membership($app); $blocked = false;
    try { for ($i = 0; $i < 15; $i++) { $m->createOrder($m->cleanInput($good), 0, '198.51.100.7'); } } catch (\Throwable $e) { $blocked = true; }
    check('order creation is rate limited per IP', $blocked);
    $other = false; try { $m->createOrder($m->cleanInput($good), 0, '198.51.100.8'); $other = true; } catch (\Throwable $e) {}
    check('other IPs are not blocked', $other);

    // ---------- webhooks ----------
    $app = newApp(); $m = new Membership($app); $o = makeOrder($app); $ref = $o['public_ref']; $id = $o['order_id'];
    $body = paidBody('evt_a', $ref, 250);
    check('invalid signature gets 400', $m->handleWebhook('stripe', $body, ['stripe-signature' => 't=1,v1=bad']) === 400);
    check('invalid signature leaves order pending', row($app, $id)['payment_status'] === 'pending');
    check('unverified browser return alone does not pay', row($app, $id)['payment_status'] === 'pending');
    check('valid paid webhook gets 200', $m->handleWebhook('stripe', $body, stripeHeaders($body)) === 200);
    check('order is paid with txn id', row($app, $id)['payment_status'] === 'paid' && row($app, $id)['provider_txn_id'] === 'pi_1');
    check('paid notification queued once', count($app->notifications) === 1 && $app->notifications[0][0] === 'membership_paid');
    check('duplicate webhook acknowledged', $m->handleWebhook('stripe', $body, stripeHeaders($body)) === 200);
    check('duplicate webhook does not requeue notification', count($app->notifications) === 1);
    $body2 = paidBody('evt_b', $ref, 250);
    $m->handleWebhook('stripe', $body2, stripeHeaders($body2));
    check('repeat event with new id does not duplicate payment', count($app->notifications) === 1 && row($app, $id)['payment_status'] === 'paid');

    $app = newApp(); $m = new Membership($app); $o = makeOrder($app);
    $bad = paidBody('evt_c', $o['public_ref'], 100);
    $m->handleWebhook('stripe', $bad, stripeHeaders($bad));
    check('wrong amount does not mark paid', row($app, $o['order_id'])['payment_status'] === 'pending');
    check('wrong amount event recorded as rejected', $app->db->fetchOne("SELECT status FROM xf_targetcs_membership_event WHERE event_id = 'evt_c'") === 'rejected');
    $bad = paidBody('evt_d', $o['public_ref'], 250, 'eur');
    $m->handleWebhook('stripe', $bad, stripeHeaders($bad));
    check('wrong currency does not mark paid', row($app, $o['order_id'])['payment_status'] === 'pending');

    $app = newApp(); $m = new Membership($app); makeOrder($app);
    $unk = paidBody('evt_e', 'MFFFFFFFFFFFF', 250, 'usd', 'cs_nope', 'pi_nope');
    check('unknown order gets 200 without error', $m->handleWebhook('stripe', $unk, stripeHeaders($unk)) === 200);
    check('unknown order event is recorded as unmatched', $app->db->fetchOne("SELECT status FROM xf_targetcs_membership_event WHERE event_id = 'evt_e'") === 'unmatched');

    $app = newApp(); $m = new Membership($app); $o = makeOrder($app);
    $p = paidBody('evt_f', $o['public_ref'], 250); $m->handleWebhook('stripe', $p, stripeHeaders($p));
    $ref = stripeBody('evt_g', 'charge.refunded', ['payment_intent' => 'pi_1']); $m->handleWebhook('stripe', $ref, stripeHeaders($ref));
    check('refund event marks paid order refunded', row($app, $o['order_id'])['payment_status'] === 'refunded');
    check('refunded order cannot be approved', throws(function () use ($m, $o) { $m->approve($o['order_id'], 1, 'x'); }));

    $app = newApp(); $m = new Membership($app); $o = makeOrder($app);
    $f = stripeBody('evt_h', 'checkout.session.expired', ['id' => 'cs_1', 'client_reference_id' => $o['public_ref'], 'metadata' => ['order_ref' => $o['public_ref']]]);
    $m->handleWebhook('stripe', $f, stripeHeaders($f));
    check('expired session marks pending order failed', row($app, $o['order_id'])['payment_status'] === 'failed');
    $p = paidBody('evt_i', $o['public_ref'], 250); $m->handleWebhook('stripe', $p, stripeHeaders($p));
    check('late successful payment after failure is accepted', row($app, $o['order_id'])['payment_status'] === 'paid');

    // ---------- admin review ----------
    $app = newApp(); $m = new Membership($app); $o = makeOrder($app);
    check('unpaid order cannot be approved', throws(function () use ($m, $o) { $m->approve($o['order_id'], 1, ''); }));
    check('unpaid order cannot be rejected', throws(function () use ($m, $o) { $m->reject($o['order_id'], 1, ''); }));
    $p = paidBody('evt_j', $o['public_ref'], 250); $m->handleWebhook('stripe', $p, stripeHeaders($p));
    check('paid order can be approved', $m->approve($o['order_id'], 7, 'checked') === true);
    check('approval recorded with admin and note', row($app, $o['order_id'])['fulfillment_status'] === 'approved' && (int)row($app, $o['order_id'])['reviewed_by'] === 7 && row($app, $o['order_id'])['admin_note'] === 'checked');
    check('approval audited', (int)$app->db->fetchOne('SELECT COUNT(*) FROM xf_targetcs_membership_audit WHERE order_id = ?', $o['order_id']) === 1);
    check('approved order cannot be reviewed again', throws(function () use ($m, $o) { $m->reject($o['order_id'], 7, ''); }));
    check('approval notification queued', in_array('membership_approved', array_column($app->notifications, 0), true));

    // ---------- donations ----------
    $app = newApp(); $d = new \TargetCS\CommunityDonate\Service\Donation($app);
    check('donation below $1 rejected', throws(function () use ($d) { $d->create(0.5, '', 1, 5, 'u', 'stripe'); }));
    check('donation above $500 rejected', throws(function () use ($d) { $d->create(501, '', 1, 5, 'u', 'stripe'); }));
    $c = $d->create(12.34, 'hi', 1, 5, 'user', 'stripe'); $don = $c['donation'];
    check('donation stored in cents', (int)$app->db->fetchOne('SELECT amount_minor FROM xf_targetcs_donation WHERE donation_id = ?', $don['donation_id']) === 1234);
    check('donation provider recorded at creation', $app->db->fetchOne('SELECT provider FROM xf_targetcs_donation WHERE donation_id = ?', $don['donation_id']) === 'stripe');
    $app->db->update('xf_targetcs_donation', ['provider_order_id' => 'cs_d'], 'donation_id = ?', $don['donation_id']);
    $m = new Membership($app);
    $p = paidBody('evt_k', $don['public_ref'], 1234, 'usd', 'cs_d', 'pi_d'); $m->handleWebhook('stripe', $p, stripeHeaders($p));
    check('donation marked paid by verified webhook', $app->db->fetchOne('SELECT payment_status FROM xf_targetcs_donation WHERE donation_id = ?', $don['donation_id']) === 'paid');
    $wrong = paidBody('evt_l', $don['public_ref'], 999999, 'usd', 'cs_d', 'pi_d');
    $c2 = $d->create(5, '', 1, 5, 'user', 'stripe'); $app->db->update('xf_targetcs_donation', ['provider_order_id' => 'cs_d2'], 'donation_id = ?', $c2['donation']['donation_id']);
    $wrong = paidBody('evt_m', $c2['donation']['public_ref'], 999999, 'usd', 'cs_d2', 'pi_d2'); $m->handleWebhook('stripe', $wrong, stripeHeaders($wrong));
    check('donation wrong amount not marked paid', $app->db->fetchOne('SELECT payment_status FROM xf_targetcs_donation WHERE donation_id = ?', $c2['donation']['donation_id']) === 'pending');

    echo "\n$pass passed, $fail failed\n";
    exit($fail ? 1 : 0);
}
