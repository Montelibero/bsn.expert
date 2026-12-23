<?php

declare(strict_types=1);

use Montelibero\BSN\MTLA\CalcDelegations\Account;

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

fwrite(STDOUT, "Assembly and Council delegation tests passed.\n");
