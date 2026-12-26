<?php

declare(strict_types=1);

use Montelibero\BSN\BSN;
use Montelibero\BSN\Controllers\MtlaController;
use Montelibero\BSN\MTLA\CalcDelegations\Account;
use Montelibero\BSN\MTLA\CalcDelegations\CalcVoices;
use Soneso\StellarSDK\StellarSDK;

require dirname(__DIR__) . '/vendor/autoload.php';

function assertDelegationTotals(Account $Delegate, int $assembly_voices, int $council_tokens): void
{
    $voices = $Delegate->getAssemblyTree()['delegated_voices'];
    $tokens = $Delegate->getCouncilTree()['delegated_token_amount'];
    if ($voices !== $assembly_voices || $tokens !== $council_tokens) {
        throw new RuntimeException(sprintf(
            'Expected delegated totals (Assembly votes, Council tokens) of (%d, %d), got (%d, %d).',
            $assembly_voices, $council_tokens, $voices, $tokens
        ));
    }
}

$Delegator = new Account('delegator', 2);
$Delegate = new Account('delegate', 3);
$Delegator->isReadyToCouncil(false);
$Delegate->isReadyToCouncil(true);
$Delegator->setDelegateAssemblyTo($Delegate);
$Delegator->setDelegateCouncilTo($Delegate);

assertDelegationTotals($Delegate, 1, 2);
$Delegator->isBrokenCouncilDelegate(true);
assertDelegationTotals($Delegate, 1, 0);
$Delegator->isBrokenAssemblyDelegate(true);
assertDelegationTotals($Delegate, 0, 0);
$Delegator->isBrokenCouncilDelegate(false);
assertDelegationTotals($Delegate, 0, 2);
$Delegator->isBrokenAssemblyDelegate(false);
assertDelegationTotals($Delegate, 1, 2);

// Enter the first cycle through a delegator who is not part of the loop.
$Calc = new CalcVoices(new StellarSDK('https://example.invalid'), 'main', 'MTLAP');
$Calc->setLogger(static function () {});
$Accounts = (new ReflectionProperty($Calc, 'Accounts'))->getValue($Calc);
$balances = [
    'entry' => 1, 'b' => 2, 'c' => 3, 'a' => 2, 'indirect' => 5,
    'x' => 2, 'y' => 2, 'candidate' => 4, 'voter' => 3,
];
foreach ($balances as $id => $tokens) {
    $Account = new Account($id, $tokens);
    $Account->isReadyToCouncil($id === 'candidate');
    $Accounts->addItem($Account);
}
(new ReflectionProperty($Calc, 'delegates_council'))->setValue($Calc, [
    'entry' => 'b', 'b' => 'c', 'c' => 'a', 'a' => 'b', 'indirect' => 'entry',
    'x' => 'y', 'y' => 'x', 'voter' => 'candidate',
]);
(new ReflectionMethod($Calc, 'processCouncilDelegations'))->invoke($Calc);
$snapshot = (new ReflectionMethod($Calc, 'analiseCouncilDelegations'))->invoke($Calc);
$candidates = (new ReflectionMethod($Calc, 'getCouncilCandidates'))->invoke($Calc, $snapshot['roots']);
if (array_keys($candidates) !== ['candidate'] || $candidates['candidate']['token_power'] !== 7) {
    throw new RuntimeException('Only the regular delegation should add weight to the candidate.');
}
$weights = array_map(static fn(array $root): int => $root['own_token_amount'] + $root['delegated_token_amount'], $snapshot['broken']);
if ($weights !== [12, 4]) {
    throw new RuntimeException('Cycles must retain separate totals without double counting.');
}

$Controller = (new ReflectionClass(MtlaController::class))->newInstanceWithoutConstructor();
$BSN = (new ReflectionClass(BSN::class))->newInstanceWithoutConstructor();
(new ReflectionProperty($Controller, 'BSN'))->setValue($Controller, $BSN);
$build = new ReflectionMethod($Controller, 'buildDelegationCycles');
$cycles = $build->invoke($Controller, $snapshot['broken']);
if ($build->invoke($Controller, []) !== [] || count($cycles) !== 2) {
    throw new RuntimeException('Each cycle must have its own section.');
}
if (
    array_column($cycles[0]['members'], 'id') !== ['a', 'b', 'c']
    || array_column($cycles[1]['members'], 'id') !== ['y', 'x']
    || $cycles[1]['incoming'] !== []
) {
    throw new RuntimeException('Cycles must retain their direction and membership.');
}
$incoming = [];
foreach ($cycles[0]['incoming'] as $edge) {
    $incoming[$edge['from']['id']] = $edge['to']['id'];
}
if ($incoming !== ['entry' => 'b', 'indirect' => 'entry']) {
    throw new RuntimeException('Both direct and indirect delegators must be shown outside the cycle.');
}

fwrite(STDOUT, "Assembly and Council delegation tests passed.\n");
