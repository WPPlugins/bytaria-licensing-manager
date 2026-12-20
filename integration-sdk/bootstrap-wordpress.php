<?php
/**
 * Shared, versioned library loader. Identical versions may be embedded by multiple plugins.
 * SPDX-License-Identifier: MIT
 * Copyright (c) 2026 Indrek Rääk
 *
 * @package Bytaria_Licensing_SDK
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
if ( ! class_exists( '\Bytaria\LicensingSDK\V017\WordPressStorage', false ) ) {
	require_once __DIR__ . '/src/WordPress.php';
}
