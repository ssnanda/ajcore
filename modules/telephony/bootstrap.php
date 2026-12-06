<?php
/**
 * Telephony Management module (M001: Zoom Phone management, billing, tenant designations, offboarding).
 * Docs: docs/architecture/telephony-management.md and telephony-m001-plan.md.
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

require_once __DIR__ . '/class-ajcore-telephony-store.php';
require_once __DIR__ . '/class-ajcore-telephony-zoom.php';
require_once __DIR__ . '/class-ajcore-telephony-sync.php';
require_once __DIR__ . '/class-ajcore-telephony-billing.php';
require_once __DIR__ . '/class-ajcore-telephony-offboarding.php';
require_once __DIR__ . '/class-ajcore-telephony-api.php';

add_action(
	'plugins_loaded',
	static function () {
		AJCore_Telephony_API::init();
		AJCore_Telephony_Sync::init();
	},
	20
);
