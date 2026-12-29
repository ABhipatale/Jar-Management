<?php

namespace App\Services;

use App\Models\Company;
use App\Models\Customer;
use App\Support\CurrentCompany;
use App\Support\Products;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Brings a shop's customer list from its old software into EasyJar (super admin only).
 *
 * File columns: name, mobile, totalPayment, item.
 *   totalPayment  negative = the customer owes money, positive = paid in advance.
 *                 EasyJar keeps it the other way round (opening_balance > 0 = owes), so only the sign flips.
 *   item          "Jar: 1, Pet Bottol: 2" = what the customer holds now → opening_jars / opening_bottles.
 *
 * Amounts and counts are never rounded, guessed or corrected. A row EasyJar cannot hold exactly
 * (e.g. a negative count) is left out and reported, and the saved totals are checked against the file.
 */
class CustomerImportService
{
    public const MAX_ROWS = 5000;

    /** Item names in the file (lower case) → our product. */
    private const ITEMS = [
        'jar' => Products::JAR, 'jars' => Products::JAR,
        'pet bottol' => Products::BOTTLE, 'pet bottle' => Products::BOTTLE, 'bottle' => Products::BOTTLE, 'bottles' => Products::BOTTLE,
    ];

    public function __construct(private JarService $jars) {}

    /** What an import would do. Saves nothing. */
    public function preview(Company $company, array $rows): array
    {
        return CurrentCompany::run($company, fn () => $this->read($rows));
    }

    /** Import every row that can be stored exactly, all or nothing. */
    public function import(Company $company, array $rows, bool $addStock): array
    {
        return DB::transaction(function () use ($company, $rows, $addStock) {
            Company::whereKey($company->id)->lockForUpdate()->first(); // a double tap must not import twice

            return CurrentCompany::run($company, function () use ($rows, $addStock) {
                $plan = $this->read($rows);
                if ($plan['needs_bottles']) {
                    throw ValidationException::withMessages(['rows' => __('या फाइलमध्ये बाटल्या आहेत. आधी या कंपनीसाठी बाटली विक्री चालू करा.')]);
                }
                $ready = array_values(array_filter($plan['rows'], fn ($r) => $r['status'] === 'ready'));
                if (! $ready) {
                    throw ValidationException::withMessages(['rows' => __('इम्पोर्ट करण्यासाठी एकही नवीन ग्राहक नाही.')]);
                }
                foreach ($plan['stock'] as $product => $s) {
                    if ($s['short'] > 0) {
                        if (! $addStock) {
                            throw ValidationException::withMessages(['add_stock' => __('दुकानाच्या स्टॉकमध्ये पुरेसे जार / बाटल्या नाहीत. कमी पडणारा स्टॉक जोडायला परवानगी द्या.')]);
                        }
                        $this->jars->addJars($s['short'], $product);
                    }
                }

                $ids = [];
                foreach ($ready as $r) {
                    $ids[] = Customer::create($r['data'] + ['status' => 'active'])->id;
                }
                $this->verify($ids, $plan['summary']);

                return $plan;
            });
        });
    }

    /** Reads the saved rows back; any difference from the file undoes the whole import. */
    private function verify(array $ids, array $expected): void
    {
        $got = ['n' => 0, 'balance' => 0.0, 'jars' => 0, 'bottles' => 0];
        foreach (array_chunk($ids, 500) as $chunk) {
            $s = CurrentCompany::table('customers')->whereIn('id', $chunk)
                ->selectRaw('COUNT(*) AS n, SUM(opening_balance) AS balance, SUM(opening_jars) AS jars, SUM(opening_bottles) AS bottles')->first();
            $got['n'] += (int) $s->n;
            $got['balance'] += (float) $s->balance;
            $got['jars'] += (int) $s->jars;
            $got['bottles'] += (int) $s->bottles;
        }
        if ($got['n'] !== $expected['ready'] || $got['jars'] !== $expected['jars'] || $got['bottles'] !== $expected['bottles']
            || abs($got['balance'] - ($expected['owes_total'] - $expected['advance_total'])) > 0.004) {
            throw new RuntimeException('Customer import: the saved totals differ from the file.');
        }
    }

    private function read(array $rows): array
    {
        $existing = Customer::query()->get(['name', 'mobile'])->mapWithKeys(fn ($c) => [$this->key($c->name, $c->mobile) => true])->all();
        $out = array_map(fn ($r, $i) => $this->row((array) $r, $i, $existing), array_values($rows), array_keys(array_values($rows)));

        // One number on several customers is allowed (a family, a shop with branches): only pointed out.
        $uses = array_count_values(array_map(fn ($r) => $r['data']['mobile'], $out));
        foreach ($out as &$r) {
            if ($r['status'] === 'ready' && $uses[$r['data']['mobile']] > 1) {
                $r['issues'][] = 'shared_mobile';
            }
        }
        unset($r);

        $ready = array_filter($out, fn ($r) => $r['status'] === 'ready');
        $balances = array_map(fn ($r) => $r['data']['opening_balance'], $ready);
        $owes = array_filter($balances, fn ($b) => $b > 0);
        $advance = array_filter($balances, fn ($b) => $b < 0);
        $jars = (int) array_sum(array_map(fn ($r) => $r['data']['opening_jars'], $ready));
        $bottles = (int) array_sum(array_map(fn ($r) => $r['data']['opening_bottles'], $ready));
        $usesBottles = (bool) array_filter($ready, fn ($r) => $r['data']['takes_bottle']);

        return [
            'summary' => [
                'total' => count($out),
                'ready' => count($ready),
                'exists' => count(array_filter($out, fn ($r) => $r['status'] === 'exists')),
                'errors' => count(array_filter($out, fn ($r) => $r['status'] === 'error')),
                'owes_count' => count($owes),
                'owes_total' => round(array_sum($owes), 2),
                'advance_count' => count($advance),
                'advance_total' => round(-array_sum($advance), 2),
                'zero_count' => count($ready) - count($owes) - count($advance),
                'jars' => $jars,
                'bottles' => $bottles,
            ],
            'stock' => [Products::JAR => $this->stock(Products::JAR, $jars), Products::BOTTLE => $this->stock(Products::BOTTLE, $bottles)],
            'needs_bottles' => $usesBottles && ! in_array(Products::BOTTLE, Products::enabled(), true),
            'rows' => $out,
        ];
    }

    /** Jars customers hold are part of the shop's total, so the shop must own at least that many. */
    private function stock(string $product, int $needed): array
    {
        $available = $needed > 0 ? $this->jars->summary($product)['available_jars'] : 0;

        return ['needed' => $needed, 'available' => $available, 'short' => max(0, $needed - $available)];
    }

    private function row(array $r, int $i, array $existing): array
    {
        $errors = [];
        $warnings = [];
        $name = trim((string) ($r['name'] ?? ''));
        if ($name === '') {
            $errors[] = 'no_name';
        } elseif (mb_strlen($name) > 120) {
            $errors[] = 'long_name';
        }

        $raw = trim((string) ($r['mobile'] ?? ''));
        $mobile = $this->mobile($raw);
        if (mb_strlen($mobile) > 15) {
            $errors[] = 'long_mobile';
        } elseif (! preg_match('/^[6-9][0-9]{9}$/', $mobile)) {
            $warnings[] = 'odd_mobile'; // kept exactly as in the file
        }

        $amount = str_replace(',', '', trim((string) ($r['balance'] ?? '')));
        if (! preg_match('/^-?\d{1,8}(\.\d{1,2}0*)?$/', $amount)) {
            $errors[] = 'bad_balance';
            $amount = '0';
        }
        [$items, $itemError] = $this->items((string) ($r['items'] ?? ''));
        if ($itemError) {
            $errors[] = $itemError;
        }

        $status = $errors ? 'error' : (isset($existing[$this->key($name, $mobile)]) ? 'exists' : 'ready');

        return [
            'row' => (int) ($r['row'] ?? $i + 2),
            'file' => ['name' => $name, 'mobile' => $raw, 'balance' => (string) ($r['balance'] ?? ''), 'items' => (string) ($r['items'] ?? '')],
            'status' => $status,
            'issues' => $errors ?: $warnings,
            'data' => [
                'name' => $name,
                'mobile' => $mobile,
                'opening_balance' => (float) $amount == 0.0 ? 0.0 : -(float) $amount,
                'opening_jars' => $items[Products::JAR] ?? 0,
                'opening_bottles' => $items[Products::BOTTLE] ?? 0,
                // Listed in the file (even with 0) = the customer takes it. Nothing listed = a jar customer.
                'takes_jar' => array_key_exists(Products::JAR, $items) || ! $items,
                'takes_bottle' => array_key_exists(Products::BOTTLE, $items),
            ],
        ];
    }

    /** "Jar: 1, Pet Bottol: 2" → [['jar' => 1, 'bottle' => 2], null], or [[], error]. */
    private function items(string $text): array
    {
        $out = [];
        foreach (array_filter(array_map('trim', explode(',', $text)), fn ($p) => $p !== '') as $part) {
            if (! preg_match('/^(.+?)\s*:\s*(-?\d{1,6})$/u', $part, $m)) {
                return [[], 'bad_items'];
            }
            $product = self::ITEMS[mb_strtolower($m[1])] ?? null;
            if (! $product) {
                return [[], 'unknown_item'];
            }
            if ((int) $m[2] < 0) {
                return [[], 'negative_items'];
            }
            if (isset($out[$product])) {
                return [[], 'bad_items'];
            }
            $out[$product] = (int) $m[2];
        }

        return [$out, null];
    }

    /** "98340 12450" / "+91 98340-12450" → "9834012450". Anything that isn't a mobile number stays as written. */
    private function mobile(string $raw): string
    {
        $d = preg_replace('/\D/', '', $raw);
        if (strlen($d) === 12 && str_starts_with($d, '91')) {
            $d = substr($d, 2);
        } elseif (strlen($d) === 11 && str_starts_with($d, '0')) {
            $d = substr($d, 1);
        }

        return preg_match('/^[6-9][0-9]{9}$/', $d) ? $d : $raw;
    }

    private function key(?string $name, ?string $mobile): string
    {
        return mb_strtolower(trim((string) $name)).'|'.$mobile;
    }
}
