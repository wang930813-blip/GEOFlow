<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSite;
use App\Models\Concerns\BelongsToAdminOwner;
use App\Services\BrandDiagnosis\BrandEntityResolver;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BrandDiagnosisBrandMention extends Model
{
    use BelongsToSite;
    use BelongsToAdminOwner;

    public const COMPETITOR_EXCLUSIONS_SCOPE = 'diagnosis_competitor_exclusions';

    protected $fillable = [
        'site_id',
        'owner_admin_id',
        'run_id',
        'question_id',
        'result_id',
        'platform',
        'brand_name',
        'mention_count',
        'mention_rank',
        'sentiment',
        'source_count',
        'is_target_brand',
        'evidence',
        'meta',
    ];

    protected function casts(): array
    {
        return [
            'site_id' => 'integer',
            'owner_admin_id' => 'integer',
            'run_id' => 'integer',
            'question_id' => 'integer',
            'result_id' => 'integer',
            'mention_count' => 'integer',
            'mention_rank' => 'integer',
            'source_count' => 'integer',
            'is_target_brand' => 'boolean',
            'meta' => 'array',
        ];
    }

    /**
     * @Name: booted
     * @Description: 在读取诊断提及时按站点过滤已确认的同主体竞品，兼容组合名称及归并行。
     *
     * @Author: cdkay
     * @CreateTime: 2026-12-04 11:10:55
     * @UpdateTime: 2026-12-04 18:01:09
     *
     * @Return: void
     */
    protected static function booted(): void
    {
        static::addGlobalScope(self::COMPETITOR_EXCLUSIONS_SCOPE, function (Builder $query): void {
            foreach ((array) config('brand_diagnosis.competitor_exclusions', []) as $siteId => $names) {
                if (! is_int($siteId) || $siteId <= 0 || ! is_array($names)) {
                    continue;
                }

                foreach ($names as $name) {
                    if (! is_string($name) || trim($name) === '') {
                        continue;
                    }

                    // 同时匹配全称和带全称的组合名称，按字面量处理名称中的通配符。
                    $pattern = '%'.strtr(trim($name), ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
                    $siteColumn = $query->qualifyColumn('site_id');
                    $targetColumn = $query->qualifyColumn('is_target_brand');
                    $brandColumn = $query->getQuery()->getGrammar()->wrap($query->qualifyColumn('brand_name'));
                    $canonicalColumn = $query->qualifyColumn('meta').'->canonical_key';
                    $canonicalKey = app(BrandEntityResolver::class)->canonicalKey($name);
                    $query->where(function (Builder $rows) use ($siteId, $siteColumn, $targetColumn, $brandColumn, $pattern, $canonicalColumn, $canonicalKey): void {
                        $rows->whereNull($siteColumn)
                            ->orWhere($siteColumn, '<>', $siteId)
                            ->orWhere($targetColumn, true)
                            ->orWhere(function (Builder $competitors) use ($brandColumn, $pattern, $canonicalColumn, $canonicalKey): void {
                                $competitors->whereRaw("$brandColumn NOT LIKE ? ESCAPE '!'", [$pattern]);
                                if ($canonicalKey !== '') {
                                    $competitors->whereRaw("LOWER(TRIM($brandColumn)) <> ?", [$canonicalKey])
                                        ->where(fn (Builder $keys) => $keys->whereNull($canonicalColumn)
                                            ->orWhere($canonicalColumn, '<>', $canonicalKey));
                                }
                            });
                    });
                }
            }
        });
    }

    public function run(): BelongsTo
    {
        return $this->belongsTo(BrandDiagnosisRun::class, 'run_id');
    }

    public function question(): BelongsTo
    {
        return $this->belongsTo(BrandDiagnosisQuestion::class, 'question_id');
    }

    public function result(): BelongsTo
    {
        return $this->belongsTo(BrandDiagnosisResult::class, 'result_id');
    }
}
