<?php
// declare(strict_types = 1); // only possible for TYPO3 >= v12

defined('TYPO3') or die();

if(!defined('TYPO3_PIXXIO_EXT_NUM')) {
    define('TYPO3_PIXXIO_EXT_NUM', 1554937800);
}

$GLOBALS['TYPO3_CONF_VARS']['SYS']['locallangXMLOverride']['de']['EXT:pixxio_extension/Resources/Private/Language/locallang_be.xlf'][]
    = 'EXT:pixxio_extension/Resources/Private/Language/Overrides/de.locallang_be.xlf';

// Global Fluid namespace for {pixxio:customMetadata(...)} and other pixx.io ViewHelpers
$GLOBALS['TYPO3_CONF_VARS']['SYS']['fluid']['namespaces']['pixxio'] ??= [];
$GLOBALS['TYPO3_CONF_VARS']['SYS']['fluid']['namespaces']['pixxio'][] = 'Pixxio\\PixxioExtension\\ViewHelpers';
