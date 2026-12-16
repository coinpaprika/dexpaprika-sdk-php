<?php

namespace DexPaprika\Utils;

use DexPaprika\Exception\DexPaprikaApiException;

class Paginator
{
    /**
     * @var object The API instance
     */
    private object $api;
    
    /**
     * @var string The method name to call
     */
    private string $method;
    
    /**
     * @var array<string, mixed> The method parameters
     */
    private array $params;
    
    /**
     * @var int Current page number
     */
    private int $currentPage = 0;
    
    /**
     * @var bool Whether there is a next page
     */
    private bool $hasNext = true;
    
    /**
     * @var array<string, mixed>|null The current page result
     */
    private ?array $currentResult = null;

    /**
     * @var string|null The cursor for the next page (cursor-paginated endpoints)
     */
    private ?string $nextCursor = null;
    
    /**
     * Create a new paginator
     *
     * @param object $api The API instance
     * @param string $method The method name to call
     * @param array<string, mixed> $params The method parameters
     */
    public function __construct(object $api, string $method, array $params = [])
    {
        $this->api = $api;
        $this->method = $method;
        $this->params = $params;
    }
    
    /**
     * Check if there is a next page
     *
     * @return bool
     */
    public function hasNextPage(): bool
    {
        return $this->hasNext;
    }
    
    /**
     * Get the next page of results
     *
     * @return array<string, mixed> The page results
     * @throws DexPaprikaApiException If the API request fails
     */
    public function getNextPage(): array
    {
        // Add page parameter to method params (ignored by cursor-based endpoints)
        // and thread the cursor through for cursor-paginated search endpoints.
        $params = array_merge($this->params, ['page' => $this->currentPage]);
        if ($this->nextCursor !== null && $this->nextCursor !== '') {
            $params['cursor'] = $this->nextCursor;
        }
        
        // Build arguments array from parameters (handling positional parameters)
        $args = [];
        $reflectionMethod = new \ReflectionMethod($this->api, $this->method);
        $requiredCount = 0;
        
        foreach ($reflectionMethod->getParameters() as $param) {
            if (!$param->isOptional()) {
                $requiredCount++;
            }
            
            $name = $param->getName();
            if (isset($params[$name])) {
                $args[] = $params[$name];
                unset($params[$name]);
            } elseif (!$param->isOptional()) {
                throw new DexPaprikaApiException("Missing required parameter: {$name}");
            }
        }
        
        // Add remaining parameters as options array if the last parameter expects an array
        if (!empty($params)) {
            $lastParam = $reflectionMethod->getParameters()[count($reflectionMethod->getParameters()) - 1] ?? null;
            if ($lastParam && $lastParam->getType() && $lastParam->getType()->getName() === 'array') {
                $args[] = $params;
            }
        }
        
        // Call the method with the arguments
        $result = $this->api->{$this->method}(...$args);
        $this->currentResult = $result;
        
        // Check if there are more pages
        $this->currentPage++;
        $pageInfo = $result['page_info'] ?? null;
        if ($pageInfo) {
            // Legacy offset-paginated endpoints (e.g. dexes list, transactions)
            $this->hasNext = $this->currentPage < ($pageInfo['total_pages'] ?? 0);
        } elseif (array_key_exists('has_next_page', $result)) {
            // Cursor-paginated search endpoints (pools/search, tokens/search)
            $this->hasNext = (bool) ($result['has_next_page'] ?? false);
            $this->nextCursor = $result['next_cursor'] ?? null;
        } else {
            $this->hasNext = false;
        }

        return $result;
    }
    
    /**
     * Get the current page result
     *
     * @return array<string, mixed>|null The current page result
     */
    public function getCurrentResult(): ?array
    {
        return $this->currentResult;
    }
    
    /**
     * Get all results by iterating through all pages
     *
     * Defaults to walking every page ($maxPages = 0, the default, keeps that
     * behaviour). On the cursor-paginated search endpoints (pools/search,
     * tokens/search, and the network-scoped methods backed by them, such as
     * getNetworkPools(), getDexPools() and getTokenPools()), paging past the
     * first page needs an API key; a free key reads 5 pages per search. Called
     * keyless, this method gets the API's 403 as soon as it asks for a second
     * page, the same way getNextPage() would, and does not catch it: it
     * propagates to the caller like any other request failure. Set a key
     * before calling this for more than one page. Get a free one at
     * https://console.dexpaprika.com.
     *
     * On a free key, pass $maxPages = 5 or less for those endpoints. The sixth
     * page gets a 403 with required tier "dev", which is thrown too, and the
     * pages already read are not returned (a $callback still receives each one).
     * Dev, Pro and Enterprise read every page.
     *
     * @param int $maxPages Maximum number of pages to fetch (0 for all pages)
     * @param callable|null $callback Optional callback function to process each page
     * @return array<int, array<string, mixed>> All results
     * @throws DexPaprikaApiException If the API request fails, including the 403 past the plan's last page
     */
    public function getAllResults(int $maxPages = 0, ?callable $callback = null): array
    {
        $allResults = [];
        $pageCount = 0;
        
        while ($this->hasNextPage() && ($maxPages === 0 || $pageCount < $maxPages)) {
            $result = $this->getNextPage();
            
            if ($callback) {
                $callback($result, $pageCount);
            }
            
            // Extract items from the result based on common patterns
            $items = null;
            foreach (['results', 'pools', 'tokens', 'dexes', 'transactions'] as $key) {
                if (isset($result[$key]) && is_array($result[$key])) {
                    $items = $result[$key];
                    break;
                }
            }
            
            if ($items) {
                $allResults = array_merge($allResults, $items);
            } else {
                // If no recognizable pattern, just add the whole result
                $allResults[] = $result;
            }
            
            $pageCount++;
        }
        
        return $allResults;
    }
} 