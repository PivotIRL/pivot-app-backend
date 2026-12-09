<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\PromoCode;
use App\Models\PromoCodeRedemption;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class PromoCodeController extends Controller
{
    public function index()
    {
        $driver = DB::getDriverName();
        $groupExpr = $driver === 'mysql'
            ? "COALESCE(batch_id, CONCAT('single:', id))"
            : "COALESCE(batch_id, 'single:' || id)";

        $groupPaginator = DB::table('promo_codes')
            ->selectRaw("{$groupExpr} as group_key, MAX(created_at) as latest_created_at, MAX(id) as latest_id")
            ->groupByRaw($groupExpr)
            ->orderByDesc('latest_created_at')
            ->orderByDesc('latest_id')
            ->paginate(20);

        $groupKeys = collect($groupPaginator->items())->pluck('group_key');
        $batchIds = $groupKeys
            ->filter(fn (string $key) => ! str_starts_with($key, 'single:'))
            ->values()
            ->all();
        $singleIds = $groupKeys
            ->filter(fn (string $key) => str_starts_with($key, 'single:'))
            ->map(fn (string $key) => (int) substr($key, 7))
            ->values()
            ->all();

        $fetchedCodes = collect();
        if (! empty($batchIds) || ! empty($singleIds)) {
            $fetchedCodes = PromoCode::query()
                ->withCount(['redemptions as redeemed_count' => fn ($query) => $query->where('status', 'redeemed')])
                ->where(function ($query) use ($batchIds, $singleIds) {
                    if (! empty($batchIds)) {
                        $query->whereIn('batch_id', $batchIds);
                    }
                    if (! empty($singleIds)) {
                        $query->orWhereIn('id', $singleIds);
                    }
                })
                ->orderBy('id')
                ->get();
        }

        $codesByGroup = $fetchedCodes->groupBy(fn (PromoCode $promo) => $promo->batch_id ?: 'single:' . $promo->id);

        $groupedItems = $groupKeys->map(function (string $groupKey) use ($codesByGroup) {
            $items = $codesByGroup->get($groupKey, collect())->values();
            if ($items->isEmpty()) {
                return null;
            }

            return [
                'group_key' => $groupKey,
                'is_batch' => $items->count() > 1,
                'primary' => $items->first(),
                'children' => $items->slice(1)->values(),
                'codes' => $items,
                'total_count' => $items->count(),
                'total_redeemed' => (int) $items->sum('redeemed_count'),
                'total_max_redemptions' => (int) $items->sum('max_redemptions'),
            ];
        })->filter()->values();

        $promoGroups = new LengthAwarePaginator(
            $groupedItems,
            $groupPaginator->total(),
            $groupPaginator->perPage(),
            $groupPaginator->currentPage(),
            [
                'path' => request()->url(),
                'query' => request()->query(),
            ]
        );

        $redemptions = PromoCodeRedemption::query()
            ->with(['promoCode:id,code', 'user:id,name'])
            ->where('status', 'redeemed')
            ->latest('redeemed_at')
            ->paginate(20, ['*'], 'redemptions_page');

        $promoUsers = User::query()->orderBy('email')->limit(250)->get(['id', 'name', 'email']);

        return view('admin.promo-codes.index', compact('promoGroups', 'promoUsers', 'redemptions'));
    }

    public function generate(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'prefix' => ['nullable', 'string', 'max:30'],
            'count' => ['required', 'integer', 'min:1', 'max:500'],
        ]);

        $rawPrefix = trim((string) ($validated['prefix'] ?? ''));
        $sanitizedPrefix = strtoupper(preg_replace('/[^A-Za-z0-9_-]/', '', $rawPrefix) ?? '');

        if ($rawPrefix !== '' && $sanitizedPrefix === '') {
            return response()->json([
                'message' => 'Required word must contain letters, numbers, hyphens, or underscores.',
            ], 422);
        }

        $codes = $this->generateUniqueCodes($sanitizedPrefix, (int) $validated['count']);

        return response()->json([
            'codes' => $codes,
            'prefix' => $sanitizedPrefix,
        ]);
    }

    public function store(Request $request)
    {
        $creationMode = $request->input('creation_mode', 'single');

        if ($creationMode === 'multiple') {
            $validated = $this->validatedMultipleData($request);
            $codes = $validated['codes'];
            $batchId = count($codes) > 1 ? (string) Str::uuid() : null;
            $sharedAttributes = [
                'discount_percent' => $validated['discount_percent'],
                'offer_tag' => $validated['offer_tag'],
                'max_redemptions' => 1,
                'assigned_user_id' => $validated['assigned_user_id'] ?? null,
                'one_per_user' => $request->boolean('one_per_user'),
                'applicable_tier' => $validated['applicable_tier'] ?? null,
                'applicable_product_id' => $validated['applicable_product_id'] ?? null,
                'expires_at' => $validated['expires_at'] ?? null,
                'active' => $request->boolean('active'),
            ];

            $createdCodes = DB::transaction(function () use ($codes, $batchId, $sharedAttributes) {
                $created = [];
                foreach ($codes as $code) {
                    $promo = PromoCode::create([
                        ...$sharedAttributes,
                        'code' => $code,
                        'batch_id' => $batchId,
                    ]);
                    $created[] = $promo->code;
                }

                return $created;
            });

            $count = count($createdCodes);
            $expiresFormatted = ! empty($validated['expires_at'])
                ? Carbon::parse($validated['expires_at'])->format('Y-m-d H:i')
                : null;

            return redirect()
                ->route('admin.promo-codes.index')
                ->with('success', $count === 1 ? 'Promo code created successfully.' : "{$count} promo codes created successfully.")
                ->with('created_promo_codes', [
                    'mode' => 'multiple',
                    'discount_percent' => (int) $validated['discount_percent'],
                    'offer_tag' => $validated['offer_tag'],
                    'max_redemptions' => 1,
                    'expires_at' => $expiresFormatted,
                    'codes' => $createdCodes,
                ]);
        }

        $validated = $this->validatedData($request);

        $promo = PromoCode::create([
            ...$validated,
            'batch_id' => null,
            'one_per_user' => $request->boolean('one_per_user'),
            'active' => $request->boolean('active'),
        ]);

        return redirect()
            ->route('admin.promo-codes.index')
            ->with('success', 'Promo code created successfully.')
            ->with('created_promo_codes', [
                'mode' => 'single',
                'discount_percent' => (int) $promo->discount_percent,
                'offer_tag' => $promo->offer_tag,
                'max_redemptions' => (int) $promo->max_redemptions,
                'expires_at' => $promo->expires_at?->format('Y-m-d H:i'),
                'codes' => [$promo->code],
            ]);
    }

    public function edit(PromoCode $promoCode)
    {
        $promoUsers = User::query()->orderBy('email')->limit(250)->get(['id', 'name', 'email']);

        return view('admin.promo-codes.edit', compact('promoCode', 'promoUsers'));
    }

    public function update(Request $request, PromoCode $promoCode)
    {
        $validated = $this->validatedData($request, $promoCode);

        $promoCode->update([
            ...$validated,
            'one_per_user' => $request->boolean('one_per_user'),
            'active' => $request->boolean('active'),
        ]);

        return redirect()->route('admin.promo-codes.index')->with('success', 'Promo code updated successfully.');
    }

    public function destroy(PromoCode $promoCode)
    {
        $promoCode->delete();

        return redirect()->route('admin.promo-codes.index')->with('success', 'Promo code deleted successfully.');
    }

    public function toggleStatus(PromoCode $promoCode)
    {
        $promoCode->update(['active' => ! $promoCode->active]);

        return redirect()->route('admin.promo-codes.index')->with('success', 'Promo code status updated successfully.');
    }

    private function validatedData(Request $request, ?PromoCode $promoCode = null): array
    {
        $request->merge(['code' => strtoupper(trim((string) $request->input('code')))]);

        return $request->validate([
            'code' => ['required', 'string', 'max:100', 'regex:/^[A-Z0-9_-]+$/', Rule::unique('promo_codes', 'code')->ignore($promoCode?->id)],
            'discount_percent' => ['required', 'integer', 'min:1', 'max:100'],
            'offer_tag' => ['required', 'string', 'max:255'],
            'max_redemptions' => ['required', 'integer', 'min:1'],
            'assigned_user_id' => ['nullable', 'integer', 'exists:users,id'],
            'one_per_user' => ['nullable', 'boolean'],
            'applicable_tier' => ['nullable', 'string', 'max:100'],
            'applicable_product_id' => ['nullable', 'string', 'max:255'],
            'expires_at' => ['nullable', 'date'],
            'active' => ['nullable', 'boolean'],
        ]);
    }

    private function validatedMultipleData(Request $request): array
    {
        $rawCodes = $request->input('codes', []);
        $normalizedCodes = is_array($rawCodes)
            ? array_values(array_map(fn ($value) => strtoupper(trim((string) $value)), $rawCodes))
            : [];

        $request->merge(['codes' => $normalizedCodes]);

        $expectedCount = max(1, (int) $request->input('max_redemptions', 1));

        return $request->validate([
            'creation_mode' => ['required', Rule::in(['single', 'multiple'])],
            'discount_percent' => ['required', 'integer', 'min:1', 'max:100'],
            'offer_tag' => ['required', 'string', 'max:255'],
            'max_redemptions' => ['required', 'integer', 'min:1', 'max:500'],
            'codes' => ['required', 'array', 'size:' . $expectedCount],
            'codes.*' => ['required', 'string', 'max:100', 'regex:/^[A-Z0-9_-]+$/', 'distinct', Rule::unique('promo_codes', 'code')],
            'assigned_user_id' => ['nullable', 'integer', 'exists:users,id'],
            'one_per_user' => ['nullable', 'boolean'],
            'applicable_tier' => ['nullable', 'string', 'max:100'],
            'applicable_product_id' => ['nullable', 'string', 'max:255'],
            'expires_at' => ['nullable', 'date'],
            'active' => ['nullable', 'boolean'],
        ], [
            'codes.required' => 'Please generate or enter promo codes before creating.',
            'codes.size' => "Please provide all {$expectedCount} promo codes matching the maximum redemptions count.",
            'codes.*.required' => 'Promo code #:position is required.',
            'codes.*.regex' => 'Promo code #:position may only contain uppercase letters, numbers, hyphens, and underscores.',
            'codes.*.distinct' => 'Promo code #:position is duplicated in this batch.',
            'codes.*.unique' => 'Promo code #:position already exists.',
        ]);
    }

    private function generateUniqueCodes(string $prefix, int $count): array
    {
        $targetLength = 8;
        $letters = 'ABCDEFGHJKLMNPQRSTUVWXYZ';
        $digits = '0123456789';
        $alphanumeric = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

        if ($prefix === '') {
            $charset = $letters;
            $suffixLength = $targetLength;
        } else {
            $remaining = $targetLength - strlen($prefix);
            if ($remaining > 0 && (10 ** $remaining) >= ($count * 10)) {
                $charset = $digits;
                $suffixLength = $remaining;
            } elseif ($remaining > 0 && (strlen($alphanumeric) ** $remaining) >= ($count * 10)) {
                $charset = $alphanumeric;
                $suffixLength = $remaining;
            } else {
                $charset = $alphanumeric;
                $suffixLength = max($remaining, 3);
                while ((strlen($charset) ** $suffixLength) < ($count * 10)) {
                    $suffixLength++;
                }
            }
        }

        $charsetLength = strlen($charset);
        $accepted = [];
        $acceptedLookup = [];
        $attempts = 0;
        $maxAttempts = 40;

        while (count($accepted) < $count && $attempts < $maxAttempts) {
            $attempts++;
            $needed = $count - count($accepted);
            $batchSize = max($needed * 2, $needed + 10);
            $candidates = [];

            for ($i = 0; $i < $batchSize; $i++) {
                $suffix = '';
                for ($j = 0; $j < $suffixLength; $j++) {
                    $suffix .= $charset[random_int(0, $charsetLength - 1)];
                }
                $candidate = $prefix . $suffix;
                if (! isset($acceptedLookup[$candidate])) {
                    $candidates[$candidate] = true;
                }
            }

            if (empty($candidates)) {
                continue;
            }

            $candidateList = array_keys($candidates);
            $existing = PromoCode::query()
                ->whereIn('code', $candidateList)
                ->pluck('code')
                ->all();
            $existingLookup = array_flip($existing);

            foreach ($candidateList as $candidate) {
                if (! isset($existingLookup[$candidate]) && ! isset($acceptedLookup[$candidate])) {
                    $accepted[] = $candidate;
                    $acceptedLookup[$candidate] = true;
                    if (count($accepted) >= $count) {
                        break;
                    }
                }
            }
        }

        return $accepted;
    }
}
