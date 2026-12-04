<?php

namespace App\Services\BrandDiagnosis;

use App\Models\BrandDiagnosisBrandMention;
use App\Models\BrandDiagnosisResult;
use App\Models\BrandDiagnosisRun;
use Illuminate\Support\Collection;
use Throwable;

class BrandDiagnosisMentionBackfillService
{
    /**
     * @Name: backfillRun
     * @Description: 逐条补采成功回答的品牌提及。有历史提及的回答按已有记录判定跳过。
     *
     * @Author: cdkay
     * @UpdateTime: 2026-12-04 11:10:55
     *
     * @Param: BrandDiagnosisRun $run 诊断任务
     * @Param: bool $onlyMissing 是否仅补采未存储提及的回答
     * @Param: string|null $platform 指定平台，空值表示全部平台
     * @Return: array{processed:int,updated:int,skipped:int,failed:int,errors:list<string>} 补采结果
     */
    public function backfillRun(BrandDiagnosisRun $run, bool $onlyMissing = true, ?string $platform = null): array
    {
        $results = $run->results()
            ->where('status', 'success')
            ->when($platform !== null, fn ($query) => $query->where('platform', $platform))
            ->with([
                'question',
                'sources',
                'brandMentions' => fn ($query) => $query->withoutGlobalScope(BrandDiagnosisBrandMention::COMPETITOR_EXCLUSIONS_SCOPE),
            ])
            ->orderBy('id')
            ->get();

        $stats = [
            'processed' => 0,
            'updated' => 0,
            'skipped' => 0,
            'failed' => 0,
            'errors' => [],
        ];

        foreach ($results as $result) {
            $stats['processed']++;

            if ($onlyMissing && $result->brandMentions->isNotEmpty()) {
                $stats['skipped']++;

                continue;
            }

            try {
                $updated = $this->backfillResult($result, $run);
                $updated ? $stats['updated']++ : $stats['skipped']++;
            } catch (Throwable $exception) {
                $stats['failed']++;
                $stats['errors'][] = sprintf(
                    'result #%d %s: %s',
                    (int) $result->id,
                    (string) $result->platform,
                    $exception->getMessage()
                );
            }
        }

        app(BrandDiagnosisMetricsCalculator::class)->refreshRun($run->refresh());

        return $stats;
    }

    public function backfillResult(BrandDiagnosisResult $result, BrandDiagnosisRun $run): bool
    {
        $answer = trim((string) $result->answer);
        if ($answer === '') {
            return false;
        }

        $client = app(DoubaoBrandDiagnosisClient::class);
        $rawMentions = $client->extractBrandMentionsFromRawResponse((array) ($result->raw_response ?? []));
        if ($rawMentions === []) {
            $rawMentions = $client->extractBrandMentionsFromEvidence(
                $answer,
                $this->sourcesPayload($result->sources),
                (string) $result->platform
            );
        }

        $metrics = app(BrandDiagnosisMetricsCalculator::class);
        $brandMentions = $metrics->normalizeBrandMentions(
            $rawMentions,
            $answer,
            (string) $run->brand_name,
            $this->sourceEvidenceText($this->sourcesPayload($result->sources)),
            (string) ($result->question?->question ?? '')
        );

        if ($brandMentions === []) {
            return false;
        }

        $targetMention = collect($brandMentions)
            ->first(fn (array $mention): bool => $metrics->isSameBrand((string) $mention['brand'], (string) $run->brand_name));

        $result->update([
            'brand_mentioned' => is_array($targetMention),
            'mention_count' => is_array($targetMention) ? (int) $targetMention['mention_count'] : 0,
            'mention_rank' => is_array($targetMention) ? (int) $targetMention['mention_rank'] : 0,
            'sentiment' => is_array($targetMention) ? (string) $targetMention['sentiment'] : $metrics->classifySentiment($answer),
            'meta' => array_merge((array) ($result->meta ?? []), [
                'mention_backfill' => [
                    'status' => 'updated',
                    'updated_at' => now()->toISOString(),
                    'source' => 'raw_response_or_evidence',
                ],
            ]),
        ]);

        $this->replaceBrandMentions($result, $brandMentions, (string) $run->brand_name, $result->sources->count());

        return true;
    }

    /**
     * @param  Collection<int,\App\Models\BrandDiagnosisSource>  $sources
     * @return list<array{title:string,url:string,type:string,meta:array<string,mixed>}>
     */
    private function sourcesPayload(Collection $sources): array
    {
        return $sources
            ->map(static fn ($source): array => [
                'title' => (string) $source->title,
                'url' => (string) $source->url,
                'type' => (string) $source->source_type,
                'meta' => (array) ($source->meta ?? []),
            ])
            ->values()
            ->all();
    }

    /**
     * @param  list<array{title:string,url:string,type:string,meta:array<string,mixed>}>  $sources
     */
    private function sourceEvidenceText(array $sources): string
    {
        return collect($sources)
            ->map(static function (array $source): string {
                $text = collect([
                    (string) ($source['title'] ?? ''),
                    (string) data_get($source, 'meta.summary', ''),
                    (string) data_get($source, 'meta.snippet', ''),
                    (string) data_get($source, 'meta.content', ''),
                ])
                    ->filter(static fn (string $value): bool => trim($value) !== '')
                    ->implode(' ');

                return trim((string) preg_replace('/\s+/u', ' ', $text));
            })
            ->filter(static fn (string $value): bool => trim($value) !== '')
            ->implode(BrandDiagnosisMetricsCalculator::SOURCE_UNIT_SEPARATOR);
    }

    /**
     * @Name: replaceBrandMentions
     * @Description: 补采时完整替换单条回答以前存储的提及，以支持重复补采。
     *
     * @Author: cdkay
     * @UpdateTime: 2026-12-04 11:10:55
     *
     * @Param: BrandDiagnosisResult $result 诊断回答
     * @Param: list<array<string,mixed>> $brandMentions 品牌提及列表
     * @Param: string $targetBrandName 目标品牌名称
     * @Param: int $sourceCount 引用来源数量
     * @Return: void
     */
    private function replaceBrandMentions(BrandDiagnosisResult $result, array $brandMentions, string $targetBrandName, int $sourceCount): void
    {
        $result->brandMentions()->withoutGlobalScope(BrandDiagnosisBrandMention::COMPETITOR_EXCLUSIONS_SCOPE)->delete();

        foreach ($brandMentions as $mention) {
            $result->brandMentions()->create([
                'site_id' => (int) $result->site_id,
                'run_id' => (int) $result->run_id,
                'question_id' => (int) $result->question_id,
                'platform' => (string) $result->platform,
                'brand_name' => (string) $mention['brand'],
                'mention_count' => max(1, (int) $mention['mention_count']),
                'mention_rank' => max(0, (int) $mention['mention_rank']),
                'sentiment' => (string) $mention['sentiment'],
                'source_count' => max((int) ($mention['source_count'] ?? 0), $sourceCount),
                'is_target_brand' => app(BrandDiagnosisMetricsCalculator::class)->isSameBrand((string) $mention['brand'], $targetBrandName),
                'evidence' => (string) ($mention['evidence'] ?? ''),
                'meta' => (array) ($mention['meta'] ?? []),
            ]);
        }
    }
}
