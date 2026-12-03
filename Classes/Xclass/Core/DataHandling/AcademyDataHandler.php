<?php
namespace Digicademy\Academy\Xclass\Core\DataHandling;

use TYPO3\CMS\Backend\Utility\BackendUtility;
use TYPO3\CMS\Core\Database\RelationHandler;
use TYPO3\CMS\Core\Utility\MathUtility;
use TYPO3\CMS\Core\DataHandling\DataHandler;

class AcademyDataHandler extends DataHandler
{

    /**
     * Processes child records in an inline (IRRE) element when the parent record is copied.
     *
     * @param string $table
     * @param int $uid
     * @param string $field
     * @param mixed $value
     * @param array $row
     * @param array $conf
     * @param int $realDestPid
     * @param int $language
     * @param array $workspaceOptions
     * @return string
     */
    protected function copyRecord_processRelation(
        $table,
        $uid,
        $field,
        $value,
        $row,
        $conf,
        $realDestPid,
        $language,
        array $workspaceOptions
    ): string {
        // Fetch the related child records using \TYPO3\CMS\Core\Database\RelationHandler
        /** @var RelationHandler $dbAnalysis */
        $dbAnalysis = $this->createRelationHandlerInstance();
        $dbAnalysis->start($value, $conf['foreign_table'], '', $uid, $table, $conf);
        $isLocalization = $language > 0 && BackendUtility::isTableLocalizable($table) && $language != $row[$GLOBALS['TCA'][$table]['ctrl']['languageField']];
        // RelationHandler doesn't filter children by language, so a default language parent also gets translated
        // children that still point to it, e.g. relations translated from the other side (person, unit, ...) before
        // this parent had a translation; localizing such a translation again would duplicate it. A translation used
        // as source of another translation has translated children on purpose, so it isn't affected.
        $isDefaultLanguageParent = (int)$row[$GLOBALS['TCA'][$table]['ctrl']['languageField']] === 0;
        $childTranslations = $isLocalization && $isDefaultLanguageParent
            ? $this->getChildTranslations($dbAnalysis->itemArray)
            : [];
        $childIds = array_map('intval', array_column($dbAnalysis->itemArray, 'id'));
        // Walk through the items, copy them and remember the new id:
        foreach ($dbAnalysis->itemArray as $k => $v) {
            $newId = null;
            // If language is set and differs from original record, this isn't a copy action but a localization of our parent/ancestor:
            if ($isLocalization) {

                // a child that is a translation itself is only kept if it is in the target language and its default
                // language record isn't a child as well (that one is localized below and already resolves to it)
                if (isset($childTranslations[$v['table']][(int)$v['id']])) {
                    $childTranslation = $childTranslations[$v['table']][(int)$v['id']];
                    if ($childTranslation['language'] != $language || in_array($childTranslation['parent'], $childIds, true)) {
                        unset($dbAnalysis->itemArray[$k]);
                        continue;
                    }
                    $dbAnalysis->itemArray[$k]['id'] = (int)$v['id'];
                    continue;
                }

                // Children should be localized when the parent gets localized the first time, just do it:
                // $newId = $this->localize($v['table'], $v['id'], $language);

                // 2023-01-01, patch by @metacontext - no, not just do it :)
                // in certain scenarios (like relation between localized <> not localized entities)
                // a correct localization might already exist; in case a not localized record with an existing relation gets
                // localized later on just executing a localization will lead to errors / duplicated localizations; therefore we
                // need to check first if a valid localization already exists at this point
                // getRecordLocalization() returns the localization row, [] if there is none yet and false if the table is
                // not localizable; its query already matches the child's translation pointer, so the row needs no check
                $possibleExistingLocalization = BackendUtility::getRecordLocalization(
                    $v['table'],
                    $v['id'],
                    $language
                );

                // if a localization already exists use it for this child, otherwise localize the child; in both cases go
                // on with the remaining children, so all of them are mapped and registerDBList is written below
                if (!empty($possibleExistingLocalization[0]['uid'])) {
                    $newId = (int)$possibleExistingLocalization[0]['uid'];
                } else {
                    $newId = $this->localize($v['table'], $v['id'], $language);
                }

            } else {
                if (!MathUtility::canBeInterpretedAsInteger($realDestPid)) {
                    $newId = $this->copyRecord($v['table'], $v['id'], -$v['id']);
                // If the destination page id is a NEW string, keep it on the same page
                } elseif ($this->BE_USER->workspace > 0 && BackendUtility::isTableWorkspaceEnabled($v['table'])) {
                    // A filled $workspaceOptions indicated that this call
                    // has it's origin in previous versionizeRecord() processing
                    if (!empty($workspaceOptions)) {
                        // Versions use live default id, thus the "new"
                        // id is the original live default child record
                        $newId = $v['id'];
                        $this->versionizeRecord(
                            $v['table'],
                            $v['id'],
                            $workspaceOptions['label'] ?? 'Auto-created for WS #' . $this->BE_USER->workspace,
                            $workspaceOptions['delete'] ?? false
                        );
                    // Otherwise just use plain copyRecord() to create placeholders etc.
                    } else {
                        // If a record has been copied already during this request,
                        // prevent superfluous duplication and use the existing copy
                        if (isset($this->copyMappingArray[$v['table']][$v['id']])) {
                            $newId = $this->copyMappingArray[$v['table']][$v['id']];
                        } else {
                            $newId = $this->copyRecord($v['table'], $v['id'], $realDestPid);
                        }
                    }
                } elseif ($this->BE_USER->workspace > 0 && !BackendUtility::isTableWorkspaceEnabled($v['table'])) {
                    // We are in workspace context creating a new parent version and have a child table
                    // that is not workspace aware. We don't do anything with this child.
                    continue;
                } else {
                    // If a record has been copied already during this request,
                    // prevent superfluous duplication and use the existing copy
                    if (isset($this->copyMappingArray[$v['table']][$v['id']])) {
                        $newId = $this->copyMappingArray[$v['table']][$v['id']];
                    } else {
                        $newId = $this->copyRecord_raw($v['table'], $v['id'], $realDestPid, [], $workspaceOptions);
                    }
                }
            }
            // If the current field is set on a page record, update the pid of related child records:
            if ($table === 'pages') {
                $this->registerDBPids[$v['table']][$v['id']] = $uid;
            } elseif (isset($this->registerDBPids[$table][$uid])) {
                $this->registerDBPids[$v['table']][$v['id']] = $this->registerDBPids[$table][$uid];
            }
            $dbAnalysis->itemArray[$k]['id'] = $newId;
        }
        // Store the new values, we will set up the uids for the subtype later on (exception keep localization from original record):
        $value = implode(',', $dbAnalysis->getValueArray());
        $this->registerDBList[$table][$uid][$field] = $value;

        return $value;
    }

    /**
     * Returns the children that are translations, keyed by table and uid, with their language and default language uid.
     *
     * @param array $itemArray
     * @return array<string, array<int, array{language: int, parent: int}>>
     */
    protected function getChildTranslations(array $itemArray): array
    {
        $childTranslations = [];
        foreach ($itemArray as $item) {
            if (!BackendUtility::isTableLocalizable($item['table'])) {
                continue;
            }
            $languageField = $GLOBALS['TCA'][$item['table']]['ctrl']['languageField'];
            $translationParentField = $GLOBALS['TCA'][$item['table']]['ctrl']['transOrigPointerField'];
            $child = BackendUtility::getRecord($item['table'], $item['id'], $languageField . ',' . $translationParentField);
            if (!empty($child[$languageField]) && (int)$child[$languageField] > 0) {
                $childTranslations[$item['table']][(int)$item['id']] = [
                    'language' => (int)$child[$languageField],
                    'parent' => (int)$child[$translationParentField],
                ];
            }
        }

        return $childTranslations;
    }

}
