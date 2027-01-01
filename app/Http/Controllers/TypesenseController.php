<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

class TypesenseController extends Controller
{
    private const COLLECTION_CONFIG = [
        'users' => [
            'permissions' => ['view-users', 'manage-users'],
            'query_by' => 'name',
            'sort_by' => '_text_match:desc',
            'include_fields' => 'id,name,created_at,collection_name',
        ],
        'financial_metrics' => [
            'permissions' => ['view-users', 'manage-users', 'manage-settings', 'view-audits'],
            'query_by' => 'category,type',
            'sort_by' => '_text_match:desc',
            'include_fields' => 'id,amount,category,type,created_at,collection_name',
        ],
    ];

    public function getScopedKey(Request $request): JsonResponse
    {
        $allowedCollections = $this->allowedCollectionsFor($request->user());

        if (empty($allowedCollections)) {
            return response()->json(['configured' => false, 'collections' => []], 403);
        }

        $searchOnlyKey = config('scout.typesense.client-settings.search_only_key');

        if (empty($searchOnlyKey)) {
            return response()->json(['error' => 'Search service configuration error'], 500);
        }

        return response()->json([
            'configured' => true,
            'collections' => $allowedCollections,
        ]);
    }

    public function multiSearch(Request $request): JsonResponse
    {
        $allowedCollections = $this->allowedCollectionsFor($request->user());

        if (empty($allowedCollections)) {
            return response()->json(['error' => 'Forbidden'], 403);
        }

        $validated = $request->validate([
            'searches' => ['required', 'array', 'min:1', 'max:5'],
            'searches.*.collection' => ['required', 'string'],
            'searches.*.q' => ['required', 'string', 'max:200'],
            'searches.*.per_page' => ['sometimes', 'integer', 'min:1', 'max:25'],
        ]);

        $sanitizedSearches = [];

        foreach ($validated['searches'] as $search) {
            $collection = $search['collection'];

            if (!in_array($collection, $allowedCollections, true)) {
                return response()->json(['error' => 'Forbidden collection'], 403);
            }

            $cfg = self::COLLECTION_CONFIG[$collection];
            $sanitizedSearches[] = [
                'collection' => $collection,
                'q' => $search['q'],
                'query_by' => $cfg['query_by'],
                'sort_by' => $cfg['sort_by'],
                'include_fields' => $cfg['include_fields'],
                'per_page' => (int) ($search['per_page'] ?? 5),
            ];
        }

        try {
            $typesenseHost = config('scout.typesense.client-settings.nodes.0.host');
            $typesensePort = config('scout.typesense.client-settings.nodes.0.port');
            $typesenseProtocol = config('scout.typesense.client-settings.nodes.0.protocol');
            $typesenseApiKey = config('scout.typesense.client-settings.search_only_key');

            if (empty($typesenseApiKey)) {
                return response()->json(['error' => 'Search service configuration error'], 500);
            }

            $response = Http::timeout(3)
                ->withHeaders([
                    'X-TYPESENSE-API-KEY' => $typesenseApiKey,
                    'Content-Type' => 'application/json',
                ])
                ->post("{$typesenseProtocol}://{$typesenseHost}:{$typesensePort}/multi_search", [
                    'searches' => $sanitizedSearches,
                ]);

            return response()->json($response->json());
        } catch (\Exception $e) {
            return response()->json(['error' => 'Search service unavailable'], 503);
        }
    }

    /**
     * @return list<string>
     */
    private function allowedCollectionsFor(?User $user): array
    {
        if (!$user) {
            return [];
        }

        $allowed = [];

        foreach (self::COLLECTION_CONFIG as $collection => $config) {
            if ($user->canAny($config['permissions'])) {
                $allowed[] = $collection;
            }
        }

        return $allowed;
    }
}
