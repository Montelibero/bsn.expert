<?php

declare(strict_types=1);

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Response;
use Montelibero\BSN\Account;
use Montelibero\BSN\BSN;
use Montelibero\BSN\Controllers\MtlaController;
use Montelibero\BSN\CouncilSnapshot;
use Montelibero\BSN\CurrentUser;
use Montelibero\BSN\EurmtlReport2Config as Eurmtl;
use Montelibero\BSN\MongoCacheManager;
use Montelibero\BSN\RequestSession;
use Montelibero\BSN\TFM\TfmCouncil;
use Montelibero\BSN\TFM\TfmCouncilUpdate;
use Montelibero\BSN\TFM\TfmDonations;
use Soneso\StellarSDK\AbstractTransaction;
use Soneso\StellarSDK\Crypto\KeyPair;
use Soneso\StellarSDK\Crypto\StrKey;
use Soneso\StellarSDK\Responses\Account\AccountResponse;
use Soneso\StellarSDK\Responses\Operations\OperationResponse;
use Soneso\StellarSDK\Responses\Operations\OperationType;
use Soneso\StellarSDK\SetOptionsOperation;
use Soneso\StellarSDK\StellarSDK;

require dirname(__DIR__) . '/vendor/autoload.php';

error_reporting(E_ALL & ~E_DEPRECATED);

function assertTfm(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

$now = strtotime('2026-12-26T15:04:10Z');
$archive = TfmDonations::archive();
$all = TfmDonations::totals($archive);
$year = TfmDonations::totals($archive, $now - 365 * 86400);
assertTfm([$all['count'], count($all['donors']), $all['amount']] === [269, 49, '14814.2533883'], 'Archive totals');
assertTfm([$year['count'], count($year['donors']), $year['amount']] === [53, 8, '1082.4358803'], 'Rolling year');
$ids = [];
foreach ($archive as $row) {
    $ids[$row['hash'] . ':' . $row['operation']] = true;
    assertTfm($row['url'] === 'https://stellar.expert/explorer/public/tx/' . $row['hash'], 'Transaction URL');
}
assertTfm(count($ids) === count($archive), 'Duplicate archive operation');

[$a, $b, $c, $d] = array_map(static fn () => KeyPair::random()->getAccountId(), range(1, 4));
$payment = [
    'type_i' => OperationType::PAYMENT, 'transaction_successful' => true, 'from' => $a, 'to' => TfmDonations::IN,
    'source_account' => $a, 'id' => '4099', 'paging_token' => '4099', 'transaction_hash' => str_repeat('a', 64),
    'created_at' => '2026-12-25T00:00:00Z', 'amount' => '0.0000001', 'asset_type' => 'credit_alphanum12',
    'asset_code' => 'EURMTL', 'asset_issuer' => Eurmtl::ISSUER,
];
$op = static fn (array $override) => TfmDonations::fromOperation(OperationResponse::fromJson($override + $payment));
assertTfm($op([])['operation'] === 3 && $op([])['amount'] === '0.0000001', 'Payment operation index and precision');
foreach ([
    ['transaction_successful' => false], ['to' => $a], ['from' => TfmDonations::MAIN], ['from' => TfmDonations::IN],
    ['asset_code' => 'FAKE'], ['asset_issuer' => $b], ['type_i' => OperationType::PATH_PAYMENT],
    ['type_i' => OperationType::PATH_PAYMENT_STRICT_SEND], ['asset_type' => 'native'],
] as $override) {
    assertTfm($op($override) === null, 'Unexpected donation: ' . json_encode($override));
}
$two = TfmDonations::totals([$op([]), $op(['id' => '4100', 'paging_token' => '4100'])]);
assertTfm($two['donors'][$a]['count'] === 2 && $two['amount'] === '0.0000002', 'Count operations, not envelopes');

$page = static fn (array $records) => new Response(200, [], json_encode(['_embedded' => ['records' => $records]]));
$prior = ['id' => '4098', 'paging_token' => '4098'] + $payment;
$newer = ['id' => '4100', 'paging_token' => '4100', 'asset_type' => 'native'] + $payment;
$handler = new MockHandler([$page([$newer, $payment]), $page([$prior]), $page([$newer]), $page([])]);
$Horizon = new StellarSDK('https://example.invalid');
$Horizon->setHttpClient(new Client(['handler' => $handler]));
$Reader = new TfmDonations($Horizon, new MongoDB\Driver\Manager(), 'unused');
$Since = new ReflectionMethod($Reader, 'since');
[$new, $cursor] = $Since->invoke($Reader, 4098);
assertTfm($cursor === 4100 && $new === [$op([])], 'Page through to the exact old cursor and skip unrelated payments');
assertTfm(str_contains($handler->getLastRequest()->getUri()->getQuery(), 'cursor=4099'), 'Fetch the next page from its last operation');
$gap = false;
try {
    $Since->invoke($Reader, 4098);
} catch (RuntimeException) {
    $gap = true;
}
assertTfm($gap, 'Missing overlap must not silently advance the history');

$node = static fn (?string $target = null, bool $corporate = false): array => compact('target', 'corporate');
$donor = static fn (string $amount, int $age = 0): array => ['amount' => $amount, 'last' => $now - $age * 86400];
$donors = [$a => $donor('500', 180), $b => $donor('5', 1), $d => $donor('1000')];
$nodes = [$a => $node($b, true), $b => $node($c), $c => $node(), $d => $node(null, true)];
$calc = TfmCouncil::calculate($donors, $nodes, $now);
assertTfm($calc['weights'] === [$c => 3] && $calc['unilateral'], 'Activity applies to the full group without a personal donation');
assertTfm($calc['groups'][$c]['delegated'] === '505.0000000' && $calc['groups'][$d]['reasons'] === ['corporate'], 'Corporate delegations');
$nodes[$c] = $node($b);
$cycles = TfmCouncil::calculate($donors, $nodes, $now);
assertTfm(!$cycles['weights'] && $cycles['cycles'][0]['path'] === [$a, $b, $c, $b] && count($cycles['cycles']) === 2, 'Cycle including inbound funds');

$donors = $nodes = [];
for ($i = 1; $i <= 11; ++$i) {
    $donors['id' . $i] = $donor($i <= 6 ? '240' : '120', $i);
    $nodes['id' . $i] = $node();
}
$top = TfmCouncil::calculate($donors, $nodes, $now);
assertTfm(count($top['weights']) === 10 && !isset($top['weights']['id7']) && isset($top['weights']['id11']), 'Earlier last donation wins');
assertTfm($top['total'] === 16 && $top['threshold'] === 11 && !$top['unilateral'], 'Ceiling of two thirds');
$limit = TfmCouncil::calculate(
    [$a => $donor('119.9999999'), $b => $donor('239.9999999', 90), $c => $donor('480', 91)],
    [$a => $node(), $b => $node(), $c => $node()], $now,
);
assertTfm($limit['weights'] === [$b => 1], 'Exact weight and 90-day boundaries');

$Cache = new class extends MongoCacheManager {
    public ?array $saved = null;
    public function __construct() {}
    public function fetch(string $key): ?array { return $this->saved; }
    public function store(string $key, mixed $data, ?int $ttl = null, array $meta = []): array
    {
        return $this->saved = compact('data', 'ttl');
    }
};
$SDK = new class('https://example.invalid') extends StellarSDK {
    public array $accounts;
    public function requestAccount(string $accountId): AccountResponse
    {
        return AccountResponse::fromJson(['account_id' => $accountId] + $this->accounts[$accountId]);
    }
};
$recent = ['type_i' => OperationType::SET_OPTIONS, 'transaction_successful' => true, 'source_account' => TfmDonations::MAIN,
    'signer_weight' => 0, 'created_at' => '2026-12-25T00:00:00Z'];
$SDK->setHttpClient(new Client(['handler' => new MockHandler([
    new Response(200, [], json_encode(['_embedded' => ['records' => [$recent]]])),
])]));
$signer = static fn (string $key, int $weight): array => ['type' => 'ed25519_public_key'] + compact('key', 'weight');
$eurmtl = ['asset_code' => Eurmtl::EURMTL_CODE, 'asset_issuer' => Eurmtl::ISSUER];
foreach ([TfmDonations::MAIN => '12.9999999', TfmDonations::IN => '3.0000002'] as $id => $balance) {
    $SDK->accounts[$id] = [
        'sequence' => '41', 'signers' => [$signer($id, 0), $signer($a, 2)],
        'thresholds' => ['low_threshold' => 1, 'med_threshold' => 1, 'high_threshold' => 1],
        'balances' => [
            ['asset_issuer' => $b, 'balance' => '90'] + $eurmtl,
            ['asset_code' => 'OTHER', 'balance' => '80'] + $eurmtl,
            ['balance' => $balance] + $eurmtl,
        ],
    ];
}
$mtlac = ['asset_code' => 'MTLAC', 'asset_issuer' => MtlaController::MTLA_ACCOUNT, 'balance' => '1'];
$SDK->accounts[$b] = ['data' => ['tfm_delegate' => base64_encode($c)], 'balances' => [$mtlac]];
$SDK->accounts[$c] = ['data' => [], 'balances' => [['asset_issuer' => $b] + $mtlac, ['balance' => '0'] + $mtlac]];
$history = ['year' => ['donors' => [$b => $donor('240')]], 'stale' => false, 'checked' => $now];
$Council = new TfmCouncil($SDK, $Cache);
$BSN = new class extends BSN {
    private array $accounts = [];
    public function __construct() {}
    public function makeAccountById(string $id): Account { return $this->accounts[$id] ??= Account::fromId($id); }
};
$BSN->makeAccountById($b)->addBalanceRecord('MTLAC', 1);
$BSN->makeAccountById($c)->addBalanceRecord('MTLAP', 1);
$User = new CurrentUser($BSN, new RequestSession(false));
$_SESSION = ['current_account_id' => $a];
assertTfm($Council->mainForRefresh($User, true) === null, 'Selecting a signer cannot authorize an anonymous refresh');
foreach ([$d, TfmDonations::MAIN, $b, $c, $a] as $id) {
    $_SESSION['account'] = ['id' => $id];
    $allowed = in_array($id, [$a, $b, $c], true);
    assertTfm(($Council->mainForRefresh($User, true) !== null) === $allowed, 'Manual refresh requires MTLA membership or a live Council seat');
    assertTfm(($Council->mainForRefresh($User, false) !== null) === ($id === $a), 'Only a live signer may force refresh through the XDR route');
}
$SDK->accounts[$c]['data']['tfm_delegate'] = base64_encode('invalid');
$partial = $Council->review($history, $now, $a, true);
assertTfm(isset($partial['accounts'][TfmDonations::MAIN]['weights'][$a]) && !isset($partial['weights']) && !isset($partial['transaction']), 'Keep current signers without guessing a broken chain');
assertTfm($partial['balance'] === '16.0000001', 'Sum exact EURMTL balances even if a delegation is invalid');
$SDK->accounts[$c]['data'] = [];
foreach ([null, $c, TfmDonations::MAIN] as $viewer) {
    $review = $Council->review($history, $now, $viewer, true);
    assertTfm(!$review['can_update'] && !$review['transaction'], 'Visitors, candidates and master key cannot get XDR');
}
$review = $Council->review($history, $now, $a, true);
assertTfm($Cache->saved['ttl'] === 3 * 86400, 'Both councils use the same three-day cache');
assertTfm(CouncilSnapshot::withAge(['fetched_at' => time()])['is_fresh'], 'Fresh snapshot label');
assertTfm(CouncilSnapshot::withAge(['fetched_at' => time() - 86400])['is_stale_cache'], 'Day-old snapshot label');
assertTfm($review['accounts'][TfmDonations::MAIN] === $review['accounts'][TfmDonations::IN], 'Balances do not change council composition');
assertTfm($Council->review($history, $now, null, false)['balance'] === '16.0000001', 'Cached balance of both accounts for visitors');
$SDK->accounts[TfmDonations::IN]['balances'][2]['balance'] = '153.0000002';
assertTfm($Council->review($history, $now + 3600, null, false)['balance'] === '16.0000001', 'Reading within TTL must keep the existing snapshot');
$_SESSION['account'] = ['id' => $c];
$manual = $Council->review($history, $now, $c, false, $Council->mainForRefresh($User, true));
assertTfm($manual['balance'] === '166.0000001' && !$manual['can_update'] && !$manual['transaction'], 'Refresh updates both balances without granting XDR');
$SDK->accounts[TfmDonations::IN]['balances'][2]['balance'] = '154.0000002';
$fresh = $Council->review(['checked' => $now + 1] + $history, $now + 1, null, false);
assertTfm($fresh['balance'] === '167.0000001', 'Balance must refresh with newer payment history, even for an existing donor');
assertTfm($review['recent'] && $review['unilateral'] && $review['transaction'], 'Weekly and unilateral warnings must not block XDR');
assertTfm(!str_contains(serialize($Cache->saved), $review['transaction']['xdr']), 'Never cache an XDR');
$Tx = AbstractTransaction::fromEnvelopeBase64XdrString($review['transaction']['xdr']);
assertTfm(!$Tx->getSignatures() && $Tx->getSourceAccount()->getAccountId() === TfmDonations::MAIN && (string) $Tx->getSequenceNumber() === '42', 'Unsigned envelope from TFM');
$operations = $Tx->getOperations();
assertTfm(count($operations) === 4, 'Two signer changes per account');
foreach ($operations as $i => $Operation) {
    assertTfm($Operation instanceof SetOptionsOperation && $Operation->getSourceAccount()?->getAccountId() === ($i < 2 ? null : TfmDonations::IN), 'Correct operation source');
    $key = StrKey::encodeAccountId($Operation->getSignerKey()->getEd25519());
    assertTfm([$key, $Operation->getSignerWeight()] === ($i % 2 ? [$c, 2] : [$a, 0]), 'Remove old signer and set calculated weight');
    if ($i % 2) {
        assertTfm([$Operation->getMasterKeyWeight(), $Operation->getLowThreshold(), $Operation->getMediumThreshold(), $Operation->getHighThreshold()] === [0, 2, 2, 2], 'All thresholds and master weight');
    }
}
$history['stale'] = true;
$saved = $Cache->saved;
assertTfm(!$Council->review($history, $now, $a, true)['transaction'], 'History gap must block XDR');
assertTfm($Cache->saved === $saved, 'Failed payment sync must preserve the previous Council snapshot');
$history['stale'] = false;
$SDK->accounts[TfmDonations::MAIN]['signers'][1] = $signer($d, 2);
$_SESSION['account'] = ['id' => $a];
assertTfm($Council->mainForRefresh($User, true) === null, 'Cached seat must not authorize a removed signer');
assertTfm(!$Council->review($history, $now, $a, true)['transaction'], 'Recheck removed signer against live data');
$accounts = $review['accounts'];
assertTfm(!TfmCouncilUpdate::changes($accounts, [], 0), 'Empty council must not clear signers');
assertTfm(!TfmCouncilUpdate::changes($accounts, [$a => 2], 1), 'Unchanged composition');
$accounts[TfmDonations::IN]['thresholds'][0] = 2;
$changes = TfmCouncilUpdate::changes($accounts, [$a => 2], 1);
$update = TfmCouncilUpdate::build($SDK->requestAccount(TfmDonations::MAIN), $changes, 1);
$only = AbstractTransaction::fromEnvelopeBase64XdrString($update['xdr'])->getOperations();
assertTfm(count($only) === 1 && $only[0]->getSourceAccount()->getAccountId() === TfmDonations::IN
    && $only[0]->getSignerKey() === null && $only[0]->getLowThreshold() === 1, 'Threshold-only drift on donation account');

fwrite(STDOUT, "TFM regression tests passed.\n");
