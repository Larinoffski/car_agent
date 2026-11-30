<?php

namespace App\Modules\Listings\Jobs;

use App\Modules\Listings\Models\Listing;
use App\Modules\Listings\Models\ListingTranslation;
use App\Modules\Listings\Translation\ListingTranslationText;
use App\Modules\Listings\Translation\TranslationBatchResult;
use App\Shared\Embedding\BatchEmbedding;
use App\Shared\Embedding\Embedder;
use App\Shared\Embedding\EmbeddingHash;
use App\Shared\Translation\Language;
use App\Shared\Translation\Translator;
use App\Shared\VectorStore\VectorStore;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use UnexpectedValueException;

/**
 * Translates a batch of listings into one language and embeds the translations in the same pass (ADR 0061). A
 * listing whose stored translation matches the hash of its current source text and the translator model is not sent
 * to the translator; one whose embedding also matches is not touched at all, so running the job again costs reads
 * and no call (`$force` translates again regardless). Same three steps as EmbedListings, so that no lock or
 * connection is held while a (possibly remote) provider works: read and hash without a lock; translate and embed;
 * then, in one short transaction, lock the listings with SKIP LOCKED and write each result only if the listing still
 * hashes to what was translated.
 */
final class TranslateListings implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    private const array COLUMNS = ['id', 'title', 'description', 'make', 'model', 'year'];

    public int $tries = 3;

    /** Seconds; a worker kills the job after this, so it bounds how long a hung provider call can hold a worker. */
    public int $timeout = 120;

    /**
     * @param  list<int>  $ids
     */
    public function __construct(
        public readonly array $ids,
        public readonly Language $language,
        public readonly bool $force = false,
    ) {}

    /** @return list<int> Seconds to wait before each retry. */
    public function backoff(): array
    {
        return [10, 60];
    }

    public function handle(Translator $translator, Embedder $embedder, VectorStore $vectors, ListingTranslationText $texts): TranslationBatchResult
    {
        if ($this->language->isSource()) {
            throw new InvalidArgumentException("Listings are not translated into {$this->language->label()}: it is the source language.");
        }

        $ids = array_values(array_unique($this->ids));
        $translatorModel = $translator->model($this->language);
        $embedderModel = $embedder->model();

        // 1. Read without a lock: the listings and their translations in this language, never the vector column.
        $existing = $this->translations($ids)->keyBy('listing_id');
        $unchanged = 0;
        /** @var array<int, array{source: string, title: string, description: string}> $toTranslate */
        $toTranslate = [];
        /** @var array<int, array{text: string, hash: string}> $toEmbed */
        $toEmbed = [];

        foreach ($this->read($ids) as $listing) {
            $sourceHash = $texts->sourceHash($translatorModel, $listing);
            $row = $existing->get($listing->id);

            if (! $this->force && $row !== null && $row->source_hash === $sourceHash) {
                $hash = $texts->embeddingHash($embedderModel, $listing, $row);
                if ($row->embedding_hash === $hash) {
                    $unchanged++;
                } else {
                    $toEmbed[$listing->id] = ['text' => $texts->embeddingText($listing, $row->title, $row->description), 'hash' => $hash];
                }

                continue;
            }

            $toTranslate[$listing->id] = ['source' => $sourceHash, 'title' => $listing->title, 'description' => $listing->description];
        }

        // 2. Translate, then embed, each outside any transaction.
        $translated = $this->translateAll($translator, $toTranslate);
        $listings = $this->read(array_keys($toTranslate))->keyBy('id');
        foreach ($translated as $id => $text) {
            $listing = $listings->get($id);
            if ($listing instanceof Listing) {
                $toEmbed[$id] = [
                    'text' => $texts->embeddingText($listing, $text['title'], $text['description']),
                    'hash' => EmbeddingHash::of($embedderModel, $texts->embeddingText($listing, $text['title'], $text['description'])),
                ];
            }
        }
        $embedded = BatchEmbedding::embed($embedder, array_map(static fn (array $item): string => $item['text'], $toEmbed));

        // 3. One short transaction: lock, check the text is still the one that was translated, write.
        $result = DB::transaction(fn (): TranslationBatchResult => $this->write($toTranslate, $translated, $toEmbed, $embedded, $translatorModel, $embedderModel, $vectors, $texts, $unchanged));

        if ($result->empty > 0) {
            Log::warning('Translations without an embedding: the text yields an all-zero vector.', ['language' => $this->language->value, 'empty' => $result->empty]);
        }

        Log::info('Listings translated.', ['language' => $this->language->value, 'translated' => $result->translated, 'reembedded' => $result->reembedded, 'unchanged' => $result->unchanged, 'empty' => $result->empty, 'skipped' => $result->skipped]);

        return new TranslationBatchResult($result->translated, $result->reembedded, $result->unchanged, $result->empty, count($ids) - $result->translated - $result->reembedded - $result->unchanged);
    }

    /**
     * @param  array<int, array{source: string, title: string, description: string}>  $toTranslate
     * @return array<int, array{title: string, description: string}> Listing id => translated text.
     */
    private function translateAll(Translator $translator, array $toTranslate): array
    {
        if ($toTranslate === []) {
            return [];
        }

        $flat = [];
        foreach ($toTranslate as $item) {
            $flat[] = $item['title'];
            $flat[] = $item['description'];
        }

        $translations = $translator->translate($flat, Language::En, $this->language);
        if (count($translations) !== count($flat)) {
            throw new UnexpectedValueException(sprintf('The translator returned %d texts for %d.', count($translations), count($flat)));
        }

        $out = [];
        foreach (array_keys($toTranslate) as $i => $id) {
            $out[$id] = ['title' => $translations[2 * $i], 'description' => $translations[2 * $i + 1]];
        }

        return $out;
    }

    /**
     * @param  array<int, array{source: string, title: string, description: string}>  $toTranslate
     * @param  array<int, array{title: string, description: string}>  $translated
     * @param  array<int, array{text: string, hash: string}>  $toEmbed
     * @param  array{vectors: array<int, list<float>>, empty: list<int>}  $embedded
     */
    private function write(array $toTranslate, array $translated, array $toEmbed, array $embedded, string $translatorModel, string $embedderModel, VectorStore $vectors, ListingTranslationText $texts, int $unchanged): TranslationBatchResult
    {
        $written = $reembedded = $empty = 0;
        $locked = $this->read(array_keys($toEmbed), lock: true);
        // Read after the lock and for the locked listings only: another worker cannot write a translation of them now.
        $rows = $this->translations(array_values(array_map(static fn (Listing $listing): int => $listing->id, $locked->all())))->keyBy('listing_id');

        foreach ($locked as $listing) {
            $id = $listing->id;
            $row = $rows->get($id);

            if (isset($toTranslate[$id])) {
                // Edited since it was read: the translation describes the old text. Leave it for the next run.
                if ($texts->sourceHash($translatorModel, $listing) !== $toTranslate[$id]['source']) {
                    continue;
                }
                $row ??= new ListingTranslation(['listing_id' => $id, 'language' => $this->language->value]);
                $row->forceFill([...$translated[$id], 'source_hash' => $toTranslate[$id]['source'], 'translator_model' => $translatorModel]);
            } elseif ($row === null || $texts->embeddingHash($embedderModel, $listing, $row) !== $toEmbed[$id]['hash']) {
                // Re-embedding a translation that changed meanwhile would store a vector of other text.
                continue;
            }

            $vector = $embedded['vectors'][$id] ?? null;
            // An all-zero vector is stored as no vector but with its hash, so that a later run sees it as current.
            $row->forceFill(['embedding_model' => $embedderModel, 'embedding_hash' => $toEmbed[$id]['hash'], 'embedded_at' => now()]);
            $row->save();

            if ($vector === null) {
                $vectors->delete('listing_translations', (string) $row->id);
                $empty++;
            } else {
                $vectors->upsert('listing_translations', (string) $row->id, $vector);
            }

            isset($toTranslate[$id]) ? $written++ : $reembedded++;
        }

        return new TranslationBatchResult($written, $reembedded, $unchanged, $empty);
    }

    /**
     * @param  list<int>  $ids
     * @return Collection<int, Listing>
     */
    private function read(array $ids, bool $lock = false): Collection
    {
        $query = Listing::query()->select(self::COLUMNS)->whereIn('id', $ids)->orderBy('id');

        return $lock ? $query->lock('FOR UPDATE SKIP LOCKED')->get() : $query->get();
    }

    /**
     * @param  list<int>  $listingIds
     * @return Collection<int, ListingTranslation>
     */
    private function translations(array $listingIds): Collection
    {
        return ListingTranslation::query()->withoutEmbedding()->where('language', $this->language->value)->whereIn('listing_id', $listingIds)->get();
    }
}
