<?php
declare(strict_types=1);

namespace Montelibero\BSN\Controllers;

use DI\Container;
use MongoDB\Driver\Manager;
use Montelibero\BSN\Account;
use Montelibero\BSN\AccountsManager;
use Montelibero\BSN\AssetVersions;
use Montelibero\BSN\BSN;
use Montelibero\BSN\ContactsManager;
use Montelibero\BSN\CurrentContacts;
use Montelibero\BSN\CurrentUser;
use Montelibero\BSN\DocumentsManager;
use Montelibero\BSN\Link;
use Montelibero\BSN\MongoCacheManager;
use Montelibero\BSN\RequestSession;
use Montelibero\BSN\StellarTomlImageManager;
use Montelibero\BSN\TwigExtension;
use Montelibero\BSN\TwigPluralizeExtension;
use Soneso\StellarSDK\Crypto\KeyPair;
use Soneso\StellarSDK\Responses\Account\AccountResponse;
use Soneso\StellarSDK\StellarSDK;
use Symfony\Bridge\Twig\Extension\TranslationExtension;
use Symfony\Component\Translation\Translator;
use Twig\Environment;
use Twig\Loader\ArrayLoader;
use Twig\Loader\FilesystemLoader;

error_reporting(E_ALL & ~E_DEPRECATED);
require dirname(__DIR__) . '/vendor/autoload.php';

// The public controller uses APCu across requests. Exercise warm and cold reads in CLI as well.
function apcu_fetch(string $key, ?bool &$success = null): mixed
{
    $success = array_key_exists($key, $GLOBALS['account_json_cache']);
    return $success ? $GLOBALS['account_json_cache'][$key] : false;
}

function apcu_store(string $key, mixed $value, int $ttl): bool
{
    $GLOBALS['account_json_cache'][$key] = $value;
    return true;
}

function checkAccountJson(bool $condition, string $message): void
{
    if (!$condition) {
        throw new \RuntimeException($message);
    }
}

$GLOBALS['account_json_cache'] = [];
$Mongo = new Manager('mongodb://127.0.0.1:1', ['serverSelectionTimeoutMS' => 1]);
$Documents = new class($Mongo, 'test') extends DocumentsManager {
    public function getDocuments(?string $source = null): array { return []; }
};
$Accounts = new class($Mongo, 'test') extends AccountsManager {
    public function fetchUsernames(): array { return []; }
};
$BSN = new BSN($Accounts, $Documents);
$Account = $BSN->makeAccountById(KeyPair::random()->getAccountId());
$Peer = $BSN->makeAccountById(KeyPair::random()->getAccountId());
$Other = $BSN->makeAccountById(KeyPair::random()->getAccountId());
$Account->setMultisig([1, 1, 1], 1, [['account' => $Peer, 'weight' => 1]]);
$Employer = $BSN->makeTagByName('Employer');
$Employee = $BSN->makeTagByName('Employee');
$Employer->setPair($Employee, true);
$Employee->setPair($Employer, true);
$Account->addLink(new Link($Employer, $Account, $Peer));
$Account->addLink(new Link($Employee, $Peer, $Account));
$Account->addLink(new Link($BSN->makeTagByName('Like'), $Account, $Other));
$Account->addLink(new Link($BSN->makeTagByName('123'), $Other, $Account));

$SDK = new class('http://127.0.0.1') extends StellarSDK {
    public ?AccountResponse $response = null;
    public int $reads = 0;

    public function requestAccount(string $accountId): AccountResponse
    {
        $this->reads++;
        return $this->response ?? throw new \RuntimeException('Horizon unavailable');
    }
};
$horizon = [
    'account_id' => $Account->getId(), 'sequence' => '1',
    'thresholds' => ['low_threshold' => 1, 'med_threshold' => 3, 'high_threshold' => 4],
    'signers' => [['key' => $Peer->getId(), 'type' => 'ed25519_public_key', 'weight' => 3]],
    'balances' => [['asset_type' => 'credit_alphanum4', 'asset_code' => 'TEST', 'asset_issuer' => $Peer->getId(), 'balance' => '8']],
];
$SDK->response = AccountResponse::fromJson($horizon);
$Session = new RequestSession(false);
$User = new CurrentUser($BSN, $Session);
$AddressBook = new class extends ContactsManager {
    public array $entries = [];
    public function __construct() {}
    public function getContacts(string $host_account_id, ?string $stellar_address = null): array { return $this->entries; }
};
$AddressBook->entries = [$Peer->getId() => ['name' => 'Private signer label']];
$Contacts = new class($BSN, $AddressBook, $User) extends CurrentContacts {
    public array $serialized = [];

    public function serialize(Account $Account, bool $ignore_contact = false): array
    {
        $this->serialized[] = $Account->getId();
        return parent::serialize($Account, $ignore_contact);
    }
};
$Container = new Container([TokensController::class => static fn() => throw new \LogicException('JSON requested token metadata')]);
$Cache = new class($Mongo, 'test') extends MongoCacheManager {
    public int $reads = 0;
    public function fetch(string $key): ?array
    {
        $this->reads++;
        return ['data' => ['items' => []]];
    }
};
$Images = new class($Mongo, 'test') extends StellarTomlImageManager {
    public int $reads = 0;
    public function applyTokenImages(array &$tokens): void { $this->reads++; }
};
$Twig = new Environment(new ArrayLoader([
    'account_page.twig' => '{{ [balances, selected_tags_tab, income_tab_url, outcome_tab_url]|json_encode|raw }}',
]));
$Translator = new Translator('en');
$Twig->addExtension(new TwigExtension($Translator, new AssetVersions(dirname(__DIR__))));
$Twig->addExtension(new TranslationExtension($Translator));
$Twig->addExtension(new TwigPluralizeExtension($Translator));
$Controller = new AccountsController($BSN, $Twig, $SDK, $Container, $User, $Contacts, $Images, $Cache, $Session);
$read = static function (array $query, string $accept = '') use ($Controller, $Account): array {
    $_GET = $query;
    $_SERVER['HTTP_ACCEPT'] = $accept;
    return json_decode($Controller->Account($Account->getId()), true, flags: JSON_THROW_ON_ERROR);
};

$_SESSION = ['account' => ['id' => $Account->getId()]];
$filtered = $read(['tag' => 'Employer'], 'application/json');
checkAccountJson(array_keys($filtered) === [
    'account', 'self_presentation', 'links', 'links_count', 'multisig', 'multisig_participations', 'signatures',
], 'Public JSON keys changed.');
checkAccountJson($filtered['links_count'] === ['outcome' => 1, 'income' => 1], 'Counts must cover the selected tag and its pair.');
checkAccountJson($filtered['links']['outcome']['Employer']['links'][$Peer->getId()]['has_pair']
    && $filtered['links']['income']['Employee']['links'][$Peer->getId()]['has_pair'], 'Reciprocal links must keep their flags.');
checkAccountJson(!in_array($Other->getId(), $Contacts->serialized, true), 'An excluded link was serialized.');
checkAccountJson($filtered['multisig']['thresholds']['med'] === 3
    && $filtered['multisig']['signers'][0]['id'] === $Peer->getId()
    && $filtered['multisig']['signers'][0]['weight'] === 3, 'JSON must use the fresh Horizon multisig.');

$_SESSION = [];
$Contacts->beginRequest();
$full = $read(['format' => 'json']);
checkAccountJson(str_contains($filtered['multisig']['signers'][0]['display_name'], 'Private signer label')
    && !str_contains($full['multisig']['signers'][0]['display_name'], 'Private signer label'), 'A shared Horizon result must use the current visitor’s signer labels.');
checkAccountJson($full['links_count'] === ['outcome' => 2, 'income' => 2], 'Unfiltered JSON lost links.');
checkAccountJson($read(['format' => 'json', 'tag' => 'bad-tag']) === $full, 'Malformed filters should leave the response unchanged.');
checkAccountJson($read(['format' => 'json', 'tag' => 'Absent'])['links'] === ['outcome' => [], 'income' => []], 'Unknown tags must have empty link groups.');
checkAccountJson($read(['format' => 'json', 'tag' => '123'])['links_count'] === ['outcome' => 0, 'income' => 0], 'Numeric tag keys must retain their legacy strict matching.');
checkAccountJson($SDK->reads === 1, 'Warm JSON requests must reuse the Horizon result.');
checkAccountJson($Cache->reads === 0 && $Images->reads === 0, 'JSON must skip issued tokens and image lookups.');

$Container->set(TokensController::class, new class extends TokensController {
    public function __construct() {}
    public function getKnownTokenByCode(string $code): ?array
    {
        throw new \RuntimeException('Token directory unavailable');
    }
});
[$balances, $active, $income, $outcome] = $read([], 'text/html');
checkAccountJson($balances['TEST-' . $Peer->getId()]['amount'] === 8 && $SDK->reads === 1,
    'HTML after JSON must reuse live balances even if the token directory is unavailable.');
$path = '/accounts/' . $Account->getId();
checkAccountJson([$active, $income, $outcome] === ['income', $path, $path . '?show_tab=outcome'],
    'An unnamed account must link straight to each tab and omit the default tab parameter.');

$Account->setUsername('alice');
foreach (['income', 'outcome'] as $tab) {
    [, $active, $income, $outcome] = $read(['tag' => 'Like', 'show_tab' => $tab], 'text/html');
    checkAccountJson([$active, $income, $outcome] === [$tab, '/@alice?tag=Like', '/@alice?tag=Like&show_tab=outcome'],
        'Named account tabs must preserve the filter and honor old explicit tab URLs.');
}

$GLOBALS['account_json_cache'] = [];
$horizon['signers'] = [];
$SDK->response = AccountResponse::fromJson($horizon);
checkAccountJson($read(['format' => 'json'])['multisig'] === null && $read(['format' => 'json'])['multisig'] === null,
    'A fresh Horizon account with no co-signers must stay so on cache hits.');
$GLOBALS['account_json_cache'] = [];
$SDK->response = null;
checkAccountJson($read(['format' => 'json'])['multisig']['thresholds']['med'] === 1, 'Horizon failure must fall back to the snapshot.');

$Twig->setLoader(new FilesystemLoader(dirname(__DIR__) . '/twig'));
$source = $Account->getId();
$target = $Peer->getId();
$BSN->assignTagCategory($Employer, 'work');
$rows = [$source => ['tags' => ['Employer' => [$target]]]];
$BSN->loadFromJson(['accounts' => $rows]);
checkAccountJson($read(['format' => 'json'])['links']['outcome']['Employer']['links'][$target]['has_pair'] === false,
    'The public JSON pairing flag must stay boolean.');
$hasMarker = static function (string $id, string $marker) use ($Controller): bool {
    $_GET = [];
    $_SERVER['HTTP_ACCEPT'] = 'text/html';
    return str_contains((string) $Controller->Account($id), $marker);
};
checkAccountJson($hasMarker($source, '❔'), 'A target outside the snapshot must show a question mark.');
checkAccountJson($hasMarker($target, '❔'), 'Incoming links must check the recipient’s record.');
$BSN->loadFromJson(['accounts' => $rows + [$target => []]]);
checkAccountJson($hasMarker($source, '🔴'), 'A present record without the required tag is unconfirmed.');
$BSN->loadFromJson(['accounts' => $rows + [$target => ['tags' => ['Employee' => [$source]]]]]);
checkAccountJson($hasMarker($source, '🟢'), 'A matching tag must confirm the link after reload.');
$BSN->loadFromJson(['accounts' => $rows]);
checkAccountJson($hasMarker($source, '❔'), 'The previous snapshot must not make a missing account look present.');

fwrite(STDOUT, "Account JSON regression tests passed.\n");
