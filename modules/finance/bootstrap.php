<?php
/**
 * Finance module (F001: Plaid banking, plus SimpleFIN Bridge as a paid second provider: institutions, accounts, balances, transactions). Engine only; the UI is AJOps.
 * Docs: docs/architecture/finance-banking.md and finance-f001-plan.md.
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

require_once __DIR__ . '/class-ajcore-finance-store.php';
require_once __DIR__ . '/class-ajcore-finance-plaid.php';
require_once __DIR__ . '/class-ajcore-finance-simplefin.php';
require_once __DIR__ . '/class-ajcore-finance-sync.php';
require_once __DIR__ . '/class-ajcore-finance-api.php';

add_action(
	'plugins_loaded',
	static function () {
		AJCore_Finance_API::init();
		AJCore_Finance_Sync::init();
	},
	20
);
