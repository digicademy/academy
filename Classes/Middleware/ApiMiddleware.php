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

namespace Digicademy\Academy\Middleware;

use Digicademy\Academy\Service\JsonSerializerService;
use Digicademy\Academy\Service\PaginationService;
use Digicademy\Academy\Domain\Repository\{
    EventsRepository,
    NewsRepository,
    PersonsRepository,
    ProductsRepository,
    ProjectsRepository,
    PublicationsRepository,
    ServicesRepository,
    UnitsRepository
};
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use TYPO3\CMS\Core\Http\JsonResponse;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\CMS\Extbase\Persistence\QueryInterface;

/**
 * PSR-15 Middleware that provides REST API endpoints for Academy entities.
 * Bypasses TYPO3 frontend rendering for maximum performance.
 *
 * @author Frodo Podschwadek <frodo.podschwadek@adwmainz.de>
 */
class ApiMiddleware implements MiddlewareInterface
{
    public function __construct(
        protected readonly PaginationService $paginationService,
        protected readonly JsonSerializerService $jsonSerializerService
    ) {}

    /**
     * Process the request and return a JSON response for API endpoints.
     *
     * @param ServerRequestInterface $request
     * @param RequestHandlerInterface $handler
     * @return ResponseInterface
     */
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $path = $request->getUri()->getPath();

        // Match pattern: /api/{entityType} or /{lang}/api/{entityType}
        // Support multilingual URLs (/, /en/, /es/)
        if (preg_match('#^(/[a-z]{2})?/api/(events|news|persons|products|projects|publications|services|units)/?$#', $path, $matches)) {
            try {
                $entityType = $matches[2]; // Entity type is in second capture group
                $queryParams = $request->getQueryParams();

                // Build filters array (CSV format expected by repository)
                $filters = [
                    'selectedCategories' => $queryParams['selectedCategories'] ?? '',
                    'selectedRoles' => $queryParams['selectedRoles'] ?? '',
                    'searchQuery' => $queryParams['searchQuery'] ?? '',
                    'selectedPids' => $queryParams['selectedPids'] ?? '',
                    'startDate' => $queryParams['startDate'] ?? '',
                    'endDate' => $queryParams['endDate'] ?? '',
                    'relatedTo' => $queryParams['relatedTo'] ?? '',
                ];

                // Parse and validate sort parameters
                $sortBy = $queryParams['sortBy'] ?? '';
                $sortOrder = strtolower($queryParams['sortOrder'] ?? 'asc');
                $orderings = [];
                if (!empty($sortBy)) {
                    $sortableFields = $this->getSortableFields($entityType);
                    if (in_array($sortBy, $sortableFields, true)) {
                        $direction = $sortOrder === 'desc'
                            ? QueryInterface::ORDER_DESCENDING
                            : QueryInterface::ORDER_ASCENDING;
                        $orderings = [$sortBy => $direction];
                    }
                }

                // Get repository and configure it to query all records
                $repository = $this->getRepositoryForEntity($entityType);

                // Get excluded PIDs from TypoScript configuration
                $excludedPids = $this->getExcludedPids($request);

                // Parse selected PIDs if provided
                $selectedPids = [];
                if (!empty($filters['selectedPids'])) {
                    $selectedPids = GeneralUtility::intExplode(',', $filters['selectedPids'], true);
                }

                // Configure repository with selected PIDs or disable storage page constraint
                $this->configureRepositoryForApi($repository, $excludedPids, $selectedPids);

                // Apply custom orderings to repository (affects findAll via defaultOrderings)
                if (!empty($orderings)) {
                    $repository->setDefaultOrderings($orderings);
                }

                // Execute query
                $hasFilters = $filters['selectedCategories'] || $filters['selectedRoles'] || $filters['searchQuery'] || $filters['selectedPids'] || $filters['startDate'] || $filters['endDate'] || $filters['relatedTo'];
                $queryResult = $hasFilters ? $repository->findByFilters($filters, $orderings) : $repository->findAll();

                // Filter out excluded PIDs if configured
                if (!empty($excludedPids)) {
                    $filteredEntities = [];
                    foreach ($queryResult as $entity) {
                        if (!in_array($entity->getPid(), $excludedPids, true)) {
                            $filteredEntities[] = $entity;
                        }
                    }

                    // Manual pagination for filtered results
                    $currentPage = max(1, (int)($queryParams['currentPage'] ?? 1));
                    $itemsPerPage = max(1, (int)($queryParams['itemsPerPage'] ?? 10));
                    $pagination = $this->paginateArray($filteredEntities, $currentPage, $itemsPerPage);
                } else {
                    // Use PaginationService for unfiltered results
                    $currentPage = max(1, (int)($queryParams['currentPage'] ?? 1));
                    $itemsPerPage = max(1, (int)($queryParams['itemsPerPage'] ?? 10));
                    $pagination = $this->paginationService->paginate($queryResult, $currentPage, $itemsPerPage);
                }

                // Serialize entities to JSON-ready arrays
                $serializedItems = [];
                foreach ($pagination['paginatedItems'] as $entity) {
                    $serializedItems[] = $this->jsonSerializerService->serializeEntity($entity);
                }

                // Build response with metadata
                $response = [
                    'data' => $serializedItems,
                    'pagination' => [
                        'currentPage' => $pagination['currentPage'],
                        'totalPages' => $pagination['totalPages'],
                        'itemsPerPage' => $pagination['itemsPerPage'],
                        'totalItems' => $pagination['totalItems'],
                        'hasNextPage' => $pagination['hasNextPage'],
                        'hasPreviousPage' => $pagination['hasPreviousPage'],
                    ],
                    'filters' => $filters, // Echo applied filters
                    'sort' => [
                        'sortBy' => $sortBy,
                        'sortOrder' => $sortOrder,
                    ],
                ];

                return new JsonResponse($response);

            } catch (\Exception $e) {
                // Handle errors gracefully with JSON response
                return new JsonResponse([
                    'error' => 'Internal server error',
                    'message' => 'Failed to fetch entities',
                    'status' => 500
                ], 500);
            }
        }

        // Not an API request - continue middleware chain
        return $handler->handle($request);
    }

    /**
     * Get the repository instance for the given entity type.
     * Instantiates repositories on-demand to avoid unnecessary initialization.
     *
     * @param string $entityType
     * @return object
     */
    private function getRepositoryForEntity(string $entityType): object
    {
        $repositoryClass = match($entityType) {
            'events' => EventsRepository::class,
            'news' => NewsRepository::class,
            'persons' => PersonsRepository::class,
            'products' => ProductsRepository::class,
            'projects' => ProjectsRepository::class,
            'publications' => PublicationsRepository::class,
            'services' => ServicesRepository::class,
            'units' => UnitsRepository::class,
            // not reached: process() only accepts the entity types listed above
            default => throw new \UnexpectedValueException('Unknown entity type "' . $entityType . '"', 1795808676),
        };

        return GeneralUtility::makeInstance($repositoryClass);
    }

    /**
     * Configure repository to query records.
     * If specific PIDs are provided, query only from those pages.
     * Otherwise, disable storage page constraint to query across all pages.
     *
     * @param object $repository
     * @param array $excludedPids (unused, kept for future repository-level filtering)
     * @param array $selectedPids Array of specific PIDs to query from (empty = all PIDs)
     * @return void
     */
    private function configureRepositoryForApi(object $repository, array $excludedPids = [], array $selectedPids = []): void
    {
        $querySettings = $repository->createQuery()->getQuerySettings();

        if (!empty($selectedPids)) {
            // Use specific storage pages when filtering by PIDs
            $querySettings->setRespectStoragePage(true);
            $querySettings->setStoragePageIds($selectedPids);
        } else {
            // Disable automatic storage page constraints to query all PIDs
            $querySettings->setRespectStoragePage(false);
        }

        $repository->setDefaultQuerySettings($querySettings);
    }

    /**
     * Get excluded PIDs from configuration.
     * Reads from site configuration or extension configuration.
     *
     * Configuration hierarchy (in order of precedence):
     * 1. Site settings: academy.json.exclude, in config/sites/<site>/settings.yaml
     *    or, if the site has no settings.yaml, in the "settings" block of its
     *    config.yaml
     * 2. Extension configuration: $GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS']['academy']['jsonApiExclude']
     *
     * @param ServerRequestInterface $request
     * @return array
     */
    private function getExcludedPids(ServerRequestInterface $request): array
    {
        try {
            // Try to get from site configuration first
            $site = $request->getAttribute('site');
            if ($site instanceof Site) {
                // Since TYPO3 13, site settings live in settings.yaml if the site has
                // one (the backend writes it when site settings are saved), and the
                // "settings" block of config.yaml is ignored then. getSettings() takes
                // care of that; getConfiguration()['settings'] only reads config.yaml.
                // getAll() returns the settings as a tree, which keeps the list intact.
                $excludeConfig = $site->getSettings()->getAll()['academy']['json']['exclude'] ?? '';

                if (!empty($excludeConfig)) {
                    if (is_array($excludeConfig)) {
                        return array_map('intval', $excludeConfig);
                    }
                    // Parse comma-separated PIDs
                    return GeneralUtility::intExplode(',', $excludeConfig, true);
                }
            }

            // Fallback: Try to get from extension configuration
            if (isset($GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS']['academy']['jsonApiExclude'])) {
                $excludeConfig = $GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS']['academy']['jsonApiExclude'];
                if (!empty($excludeConfig)) {
                    if (is_array($excludeConfig)) {
                        return array_map('intval', $excludeConfig);
                    }
                    return GeneralUtility::intExplode(',', $excludeConfig, true);
                }
            }
        } catch (\Exception $e) {
            // If configuration is not available, return empty array
        }

        return [];
    }

    /**
     * Get the list of fields that are allowed for sorting per entity type.
     * Prevents arbitrary column access and ensures only meaningful fields are sortable.
     *
     * @param string $entityType
     * @return array
     */
    private function getSortableFields(string $entityType): array
    {
        return match($entityType) {
            'persons' => ['sorting', 'familyName', 'givenName', 'additionalName'],
            'projects' => ['sorting', 'title', 'persistentIdentifier'],
            'products' => ['sorting', 'title', 'persistentIdentifier'],
            'publications' => ['title', 'persistentIdentifier'],
            'services' => ['sorting', 'title', 'persistentIdentifier'],
            'units' => ['sorting', 'title', 'persistentIdentifier'],
            'news' => ['datetime', 'title'],
            'events' => ['datetime', 'title'],
            // not reached: process() only accepts the entity types listed above
            default => throw new \UnexpectedValueException('Unknown entity type "' . $entityType . '"', 1795808677),
        };
    }

    /**
     * Paginate an array of entities manually.
     * Used when PID filtering is applied and PaginationService cannot be used.
     *
     * @param array $entities
     * @param int $currentPage
     * @param int $itemsPerPage
     * @return array
     */
    private function paginateArray(array $entities, int $currentPage, int $itemsPerPage): array
    {
        $totalItems = count($entities);
        $totalPages = (int)ceil($totalItems / $itemsPerPage);
        $currentPage = min($currentPage, max(1, $totalPages)); // Ensure valid page

        $offset = ($currentPage - 1) * $itemsPerPage;
        $paginatedItems = array_slice($entities, $offset, $itemsPerPage);

        return [
            'currentPage' => $currentPage,
            'totalPages' => $totalPages,
            'itemsPerPage' => $itemsPerPage,
            'totalItems' => $totalItems,
            'hasNextPage' => $currentPage < $totalPages,
            'hasPreviousPage' => $currentPage > 1,
            'paginatedItems' => $paginatedItems,
        ];
    }
}
