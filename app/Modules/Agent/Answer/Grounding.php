<?php

namespace App\Modules\Agent\Answer;

use App\Modules\Agent\Tools\ToolCall;

/**
 * Checks the structured answer against what the tools returned in the run (and in the earlier runs of the
 * conversation, when the caller passes them as PriorGrounding), in code, not by asking the model: a
 * listing id the answer names must have been in the result of a tool call that succeeded, and a citation must match
 * (document id and chunk position) a passage that `search_docs` returned. Whatever does not match is dropped and
 * recorded. A citation that stays is the one the tool returned, not the one the model wrote, so its offsets and
 * hash cannot be forged.
 *
 * It checks that an id or a passage was shown to the model, not that the text of the answer is true.
 */
final class Grounding
{
    /**
     * @param  array<string, mixed>  $input  The input of `final_answer`, valid against FinalAnswerSchema.
     * @param  list<ToolCall>  $calls  The tool calls of the run.
     * @param  PriorGrounding|null  $prior  What the earlier runs of the conversation returned; none by default.
     */
    public function apply(array $input, array $calls, ?PriorGrounding $prior = null): GroundingResult
    {
        $seenIds = [];
        $seenCitations = [];
        foreach ([$prior ?? new PriorGrounding, PriorGrounding::fromToolCalls($calls)] as $evidence) {
            foreach ($evidence->listingIds as $id) {
                $seenIds[$id] = true;
            }
            foreach ($evidence->citations as $citation) {
                $seenCitations[self::key($citation->documentId, $citation->chunkPosition)] = $citation;
            }
        }

        $violations = [];
        $ids = [];
        foreach ((array) ($input['listing_ids'] ?? []) as $id) {
            if (! is_int($id) || in_array($id, $ids, true)) {
                continue;
            }
            if (isset($seenIds[$id])) {
                $ids[] = $id;
            } else {
                $violations[] = "listing_id {$id} was not returned by any tool in this conversation.";
            }
        }

        $citations = [];
        foreach ((array) ($input['citations'] ?? []) as $claimed) {
            if (! is_array($claimed) || ! is_int($claimed['document_id'] ?? null) || ! is_int($claimed['chunk_position'] ?? null)) {
                continue;
            }
            $match = $seenCitations[self::key($claimed['document_id'], $claimed['chunk_position'])] ?? null;
            if ($match === null) {
                $violations[] = "citation of document {$claimed['document_id']} chunk {$claimed['chunk_position']} matches no passage returned by search_docs in this conversation.";
            } elseif (! in_array($match, $citations, true)) {
                $citations[] = $match;
            }
        }

        $followUps = array_values(array_filter((array) ($input['follow_up_questions'] ?? []), is_string(...)));

        return new GroundingResult(new FinalAnswer(is_string($input['answer'] ?? null) ? $input['answer'] : '', $ids, $citations, $followUps), $violations);
    }

    private static function key(int $documentId, int $chunkPosition): string
    {
        return "{$documentId}:{$chunkPosition}";
    }
}
