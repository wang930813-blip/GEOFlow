<?php

/**
 * Created by Codex.
 * @Date: 2026-12-04
 * @Time: 17:15:08
 * @Author: cdkay
 * @Email: network@iyuanma.net
 *
 * @File： BrandDiagnosisReportAliasMetrics.php
 * @Description: 按诊断和筛选范围计算目标品牌与指定同主体名称的报告均值。
 */

namespace App\Services\BrandDiagnosis;

use App\Models\BrandDiagnosisBrandMention;
use App\Models\BrandDiagnosisResult;
use App\Models\BrandDiagnosisRun;
use Illuminate\Support\Collection;

final class BrandDiagnosisReportAliasMetrics
{
    public function __construct(private readonly BrandEntityResolver $brandEntityResolver) {}

    /**
     * @Name: mentions
     * @Description: 仅为已配置的站点和目标品牌读取原始提及，按旧竞品榜的品牌键归并。
     *
     * @Author: cdkay
     * @CreateTime: 2026-12-04 17:15:08
     * @UpdateTime: 2026-12-04 18:01:09
     *
     * @Param: BrandDiagnosisRun $run 当前诊断
     * @Return: Collection|null 按回答索引的同主体提及，未配置时为空值
     */
    public function mentions(BrandDiagnosisRun $run): ?Collection
    {
        $siteAliases = config('brand_diagnosis.report_average_aliases', [])[$run->site_id] ?? [];
        $alias = $siteAliases[trim((string) $run->brand_name)] ?? null;
        if (! is_string($alias) || trim($alias) === '') {
            return null;
        }

        $aliasKey = $this->brandEntityResolver->canonicalKey($alias);
        if ($aliasKey === '') {
            return null;
        }

        return $run->brandMentions()
            ->withoutGlobalScopes(['current_site', 'admin_owner', BrandDiagnosisBrandMention::COMPETITOR_EXCLUSIONS_SCOPE])
            ->where('site_id', $run->site_id)
            ->where('is_target_brand', false)
            ->where('brand_name', '<>', '')
            ->orderBy('id')
            ->select(['result_id', 'brand_name', 'meta', 'mention_count', 'mention_rank', 'sentiment'])
            ->cursor()
            ->filter(fn (BrandDiagnosisBrandMention $mention): bool => $this->brandEntityResolver->canonicalKey(
                (string) $mention->brand_name,
                (string) ($mention->meta['canonical_key'] ?? ''),
            ) === $aliasKey)
            ->collect()
            ->groupBy('result_id');
    }

    /**
     * @Name: calculate
     * @Description: 对同一批成功回答分别统计两个名称，每项按两个名称等权平均。
     *
     * @Author: cdkay
     * @CreateTime: 2026-12-04 17:15:08
     * @UpdateTime: 2026-12-04 18:01:09
     *
     * @Param: Collection<int,BrandDiagnosisResult> $results 当前筛选范围的诊断回答
     * @Param: Collection|null $mentions 按回答索引的同主体提及
     * @Return: array<string,int|float|null>|null 平均指标，未配置时为空值
     */
    public function calculate(Collection $results, ?Collection $mentions): ?array
    {
        if ($mentions === null) {
            return null;
        }

        $successful = $results->where('status', 'success');
        $answerCount = $successful->count();
        if ($answerCount === 0) {
            return null;
        }

        $targetSamples = $successful->map(function (BrandDiagnosisResult $result): array {
            $rows = $result->brandMentions->where('is_target_brand', true);
            $mentioned = $rows->isNotEmpty() || $result->brand_mentioned;

            return [
                'mentioned' => (bool) $mentioned,
                'count' => $rows->isNotEmpty() ? (int) $rows->sum('mention_count') : ($mentioned ? (int) $result->mention_count : 0),
                'rank' => $mentioned ? (int) ($rows->where('mention_rank', '>', 0)->min('mention_rank') ?: $result->mention_rank) : 0,
                'sentiment' => $mentioned ? ($rows->first()?->sentiment ?? $result->sentiment) : null,
            ];
        });
        $aliasSamples = $successful->map(function (BrandDiagnosisResult $result) use ($mentions): array {
            $rows = $mentions->get($result->id, collect());

            return [
                'mentioned' => $rows->isNotEmpty(),
                // 以回答去重覆盖率，提及次数沿用竞品榜的组内求和。
                'count' => (int) $rows->sum('mention_count'),
                'rank' => (int) $rows->where('mention_rank', '>', 0)->min('mention_rank'),
                'sentiment' => $rows->first()?->sentiment,
            ];
        });

        $target = $this->summarize($targetSamples);
        $alias = $this->summarize($aliasSamples);
        $averages = [];
        foreach ($target as $key => $value) {
            // 位次和情感缺少有效样本时沿用另一组，覆盖和次数的零值参与平均。
            $averages[$key] = collect([$value, $alias[$key]])->avg();
        }

        $rateNumerators = [
            'mention_rate' => 'mentioned',
            'recommendation_rate' => 'recommendation_count',
            'top1_rate' => 'top1_count',
            'top3_rate' => 'top3_count',
            'top5_rate' => 'top5_count',
        ];
        foreach ($rateNumerators as $rate => $numerator) {
            // 两个百分比先按榜单精度取值，再计算算术平均。
            $targetRate = round($target[$numerator] * 100 / $answerCount, 1);
            $aliasRate = round($alias[$numerator] * 100 / $answerCount, 1);
            $averages[$rate] = round(($targetRate + $aliasRate) / 2, 1);
        }

        return [...$averages, 'answer_count' => $answerCount];
    }

    /**
     * @Name: summarize
     * @Description: 汇总单个名称的覆盖、提及、推荐位次和情感指标。
     *
     * @Author: cdkay
     * @CreateTime: 2026-12-04 17:15:08
     * @UpdateTime: 2026-12-04 17:15:08
     *
     * @Param: Collection $samples 单个名称在每条成功回答中的采样
     * @Return: array<string,int|float|null> 单名称的报告指标
     */
    private function summarize(Collection $samples): array
    {
        $ranks = $samples->pluck('rank')->filter(static fn (int $rank): bool => $rank > 0);
        $sentiments = $samples->pluck('sentiment')->filter(static fn ($value): bool => in_array($value, ['positive', 'neutral', 'negative'], true));
        $positive = $sentiments->filter(static fn (string $value): bool => $value === 'positive')->count();

        return [
            'mentioned' => $samples->where('mentioned', true)->count(),
            'mention_count' => $samples->sum('count'),
            'average_rank' => $ranks->avg(),
            'recommendation_count' => $ranks->count(),
            'top1_count' => $ranks->filter(static fn (int $rank): bool => $rank === 1)->count(),
            'top3_count' => $ranks->filter(static fn (int $rank): bool => $rank <= 3)->count(),
            'top5_count' => $ranks->filter(static fn (int $rank): bool => $rank <= 5)->count(),
            'positive_count' => $positive,
            'sentiment_sample_count' => $sentiments->count(),
            'positive_rate' => $sentiments->isEmpty() ? null : round($positive * 100 / $sentiments->count(), 1),
            'sentiment_rate' => $sentiments->isEmpty() ? null : (1 - $sentiments->filter(static fn (string $value): bool => $value === 'negative')->count() / $sentiments->count()) * 100,
        ];
    }
}
