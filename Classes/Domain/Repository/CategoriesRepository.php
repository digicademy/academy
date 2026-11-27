<?php

/***************************************************************
 *  Copyright notice
 *
 *  Copyright (C) 2011-2025 Academy of Sciences and Literature | Mainz
 *
 *  All rights reserved
 *
 *  This script is part of the TYPO3 project. The TYPO3 project is
 *  free software; you can redistribute it and/or modify
 *  it under the terms of the GNU General Public License as published by
 *  the Free Software Foundation; either version 2 of the License, or
 *  (at your option) any later version.
 *
 *  The GNU General Public License can be found at
 *  http://www.gnu.org/copyleft/gpl.html.
 *
 *  This script is distributed in the hope that it will be useful,
 *  but WITHOUT ANY WARRANTY; without even the implied warranty of
 *  MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 *  GNU General Public License for more details.
 *
 *  This copyright notice MUST APPEAR in all copies of the script!
 ***************************************************************/

namespace Digicademy\Academy\Domain\Repository;

use TYPO3\CMS\Extbase\Persistence\Exception\InvalidQueryException;
use \TYPO3\CMS\Extbase\Persistence\QueryInterface;
use TYPO3\CMS\Extbase\Persistence\QueryResultInterface;

/**
 * Repository for categories related to CRIS entities. With the methods
 * implemented in this repository it is possible to traverse branches
 * of a category tree and fetch the children of given parent categories
 * to a specified level in the tree.
 *
 * @author Torsten Schrade <torsten.schrade@adwmainz.de>
 *
 * @extends \TYPO3\CMS\Extbase\Persistence\Repository<\Digicademy\Academy\Domain\Model\Categories>
 */

class CategoriesRepository extends \TYPO3\CMS\Extbase\Persistence\Repository
{

    protected $defaultOrderings = array(
        'title' => QueryInterface::ORDER_ASCENDING
    );

    /**
     * Uids of the child categories found by collectChildren(), by level (1 = direct children)
     *
     * @var array<int, list<int>>
     */
    protected array $childCategoryUids = [];

    /**
     * @param integer $categoryUid
     * @param integer $maxLevels
     * @param integer $getChildrenOnLevel
     *
     * @return array
     */
    public function findAllChildren(
        int $categoryUid,
        int $maxLevels = 1,
        int $getChildrenOnLevel = 0): array
    {

        $this->childCategoryUids = [];

        $this->collectChildren($categoryUid, $maxLevels);

        if ($getChildrenOnLevel > 0 && $getChildrenOnLevel <= $maxLevels) {
            // extract specific level; a level without categories has no entry
            $result = $this->childCategoryUids[$getChildrenOnLevel] ?? [];
        } else {
            // return all levels as two-dimensional array (slice of level dimension)
            $result = array_merge(...$this->childCategoryUids);
        }

        return $result;
    }

    /**
     * @param integer $categoryUid
     * @param integer $maxLevels
     * @param integer $currentLevel
     *
     * @return boolean
     * @phpstan-impure Fills $this->childCategoryUids
     */
     protected function collectChildren(
        int $categoryUid,
        int $maxLevels,
        int $currentLevel = 1): bool
     {

        if ($currentLevel <= $maxLevels) {

            $query = $this->createQuery();

            $constraints = array();
            $constraints[] = $query->equals('parent', $categoryUid);

            $query->matching(
                $query->logicalAnd(...$constraints)
            );

            $queryResult = $query->execute();

            foreach ($queryResult as $category) {
                $categoryUid = $category->getUid();
                $this->childCategoryUids[$currentLevel][] = $categoryUid;
                self::collectChildren($categoryUid, $maxLevels, $currentLevel + 1);
            }
        }

        return true;
     }

}
