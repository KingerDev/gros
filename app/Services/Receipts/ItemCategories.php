<?php

namespace App\Services\Receipts;

use App\Models\ReceiptItemCategory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Kategórie položiek z bločkov: zabudované (config/receipts.php) a vlastné,
 * ktoré model navrhol, keď sa nehodila žiadna zabudovaná.
 */
class ItemCategories
{
    /** Hodnota, ktorou model povie „nič sa nehodí, navrhujem novú". */
    public const NEW = 'nova';

    public const FALLBACK = 'ine';

    protected const CUSTOM_PREFIX = 'x_';

    protected const CUSTOM_GROUP = 'Vlastné (navrhla AI)';

    /** @return array<string, string> kľúč → názov */
    public function builtin(): array
    {
        return array_merge(...array_values(config('receipts.groups')));
    }

    /** @return array<string, string> */
    public function custom(int $userId): array
    {
        return ReceiptItemCategory::where('user_id', $userId)->orderBy('name')->pluck('name', 'key')->all();
    }

    /**
     * Kam sa dá položka zaradiť — toto dostane model aj výber v rozhraní.
     *
     * @return array<string, string>
     */
    public function assignable(int $userId): array
    {
        return $this->builtin() + $this->custom($userId);
    }

    /**
     * Názvy všetkých kategórií, ktoré môžu byť na položke uložené
     * (vrátane starých širokých, do ktorých sa už nezaraďuje).
     *
     * @return array<string, string>
     */
    public function labels(int $userId): array
    {
        return $this->assignable($userId) + config('receipts.legacy');
    }

    /**
     * Zoskupené pre výber v rozhraní.
     *
     * @return list<array{label: string, options: list<array{key: string, label: string}>}>
     */
    public function groups(int $userId): array
    {
        $groups = config('receipts.groups');
        if ($custom = $this->custom($userId)) {
            $groups = [self::CUSTOM_GROUP => $custom] + $groups;
        }

        return collect($groups)
            ->map(fn (array $options, string $label) => [
                'label' => $label,
                'options' => collect($options)->map(fn (string $name, string $key) => ['key' => $key, 'label' => $name])->values()->all(),
            ])
            ->values()
            ->all();
    }

    /**
     * Kategória z výstupu modelu → kľúč na uloženie. Návrh novej kategórie sa
     * najprv skúsi nájsť medzi existujúcimi (aby nevznikali dvojičky), až potom
     * sa založí vlastná.
     */
    public function resolve(int $userId, ?string $key, ?string $suggestion): string
    {
        $assignable = $this->assignable($userId);

        if ($key !== null && $key !== self::NEW && isset($assignable[$key])) {
            return $key;
        }

        $name = Str::limit(Str::ucfirst(Str::squish((string) $suggestion)), 40, '');
        $slug = Str::slug($name, '_');

        if ($key !== self::NEW || $slug === '') {
            return self::FALLBACK;
        }

        foreach ($assignable as $existing => $label) {
            if ($existing === $slug || Str::slug($label, '_') === $slug) {
                return $existing;
            }
        }

        $custom = ReceiptItemCategory::firstOrCreate(
            ['user_id' => $userId, 'key' => self::CUSTOM_PREFIX.substr($slug, 0, 30)],
            ['name' => $name],
        );

        return $custom->key;
    }

    /** Vlastné kategórie, v ktorých už nie je žiadna položka, zmiznú z ponuky. */
    public function prune(int $userId): void
    {
        ReceiptItemCategory::where('user_id', $userId)
            ->whereNotIn('key', DB::table('receipt_items')
                ->join('receipts', 'receipts.id', '=', 'receipt_items.receipt_id')
                ->where('receipts.user_id', $userId)
                ->select('receipt_items.category'))
            ->delete();
    }
}
