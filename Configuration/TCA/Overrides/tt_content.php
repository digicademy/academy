<?php

use TYPO3\CMS\Core\Utility\ExtensionManagementUtility;

defined('TYPO3') or die();

$tca = [
    'tx_academy_parent' => [
        'config' => [
            'type' => 'passthrough',
        ],
    ],
    'tx_academy_tablename' => [
        'config' => [
            'type' => 'passthrough',
        ],
    ],
];

ExtensionManagementUtility::addTCAcolumns(
    'tt_content',
    $tca
);

// Register the plugins first: as content elements (CType, see
// configurePlugin() in ext_localconf.php), registerPlugin() creates their
// types in tt_content. addToAllTCAtypes() only changes types that already
// exist - called before, it silently adds nothing.
\TYPO3\CMS\Extbase\Utility\ExtensionUtility::registerPlugin('Academy', 'List', 'Academy: List entities');

\TYPO3\CMS\Extbase\Utility\ExtensionUtility::registerPlugin('Academy', 'Show', 'Academy: Show entity');

\TYPO3\CMS\Extbase\Utility\ExtensionUtility::registerPlugin('Academy', 'Search', 'Academy: Search entities');

// As content elements, the plugins no longer inherit the fields of the core's
// "list" type: add the record storage page (pages, recursive) in a tab
// "Plugin" ...
\TYPO3\CMS\Core\Utility\ExtensionManagementUtility::addToAllTCAtypes('tt_content', '--div--;LLL:EXT:core/Resources/Private/Language/Form/locallang_tabs.xlf:plugin,pages;LLL:EXT:frontend/Resources/Private/Language/locallang_ttc.xlf:pages.ALT.list_formlabel,recursive,', 'academy_list,academy_show', 'after:subheader');

// ... followed by the plugin settings (FlexForm) in a tab "Configuration".
\TYPO3\CMS\Core\Utility\ExtensionManagementUtility::addToAllTCAtypes('tt_content', '--div--;Configuration,pi_flexform,', 'academy_list,academy_show', 'after:recursive');
ExtensionManagementUtility::addPiFlexFormValue('*', 'FILE:EXT:academy/Configuration/FlexForms/ListPlugin.xml', 'academy_list');
ExtensionManagementUtility::addPiFlexFormValue('*', 'FILE:EXT:academy/Configuration/FlexForms/ShowPlugin.xml', 'academy_show');
