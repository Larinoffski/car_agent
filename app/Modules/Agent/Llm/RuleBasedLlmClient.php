<?php

namespace App\Modules\Agent\Llm;

use App\Modules\Agent\Answer\FinalAnswerSchema;
use App\Modules\Agent\Language\LanguageDetector;
use App\Modules\Agent\Tools\CreateDealerLeadTool;
use App\Modules\Agent\Tools\ToolOutput;
use App\Shared\Llm\LlmClient;
use App\Shared\Llm\LlmRequest;
use App\Shared\Llm\LlmResponse;
use App\Shared\Llm\Message;
use App\Shared\Llm\Role;
use App\Shared\Llm\StopReason;
use App\Shared\Llm\TextBlock;
use App\Shared\Llm\ToolResultBlock;
use App\Shared\Llm\ToolUseBlock;
use App\Shared\Llm\Usage;
use App\Shared\StandIn;
use App\Shared\Translation\Language;

/**
 * A MOCK, not a model (ADR 0059). It understands no language: it looks for a few English keywords and numbers in the
 * last message of the user with regular expressions and asks for one tool call, and after the tool results it writes
 * an answer that lists what the tools returned. It exists so that the HTTP flow, the storage of conversations, the
 * grounding and the confirmation of a lead can be shown end to end without a provider key (`LLM_PROVIDER=rule_based`).
 * It says nothing about how a real model would behave and must not be used to judge the agent.
 *
 * The rules, first match wins:
 *  1. contact, book or reserve + `listing <id>` + an email -> create_dealer_lead
 *  2. compare + two to four ids                              -> compare_listings
 *  3. a policy word (warranty, financing, trade-in, service, return, ...) -> search_docs
 *  4. the message is just a listing id                       -> get_listing
 *  5. anything else                                          -> search_listings with the text, and `language` when the
 *     text reads as French or Spanish (LanguageDetector, a heuristic; the answer it writes stays English)
 * A rule whose tool is not offered in the request is skipped. It holds no state: the answer is a function of the
 * request alone.
 */
final class RuleBasedLlmClient implements LlmClient, StandIn
{
    private const string MODEL = 'rule-based';

    private const int MAX_QUERY_CHARS = 200;

    private const string POLICY_WORDS = '/\b(warrant\w*|financ\w*|trade-?\s?in|service|servic\w+|return\w*|refund\w*|polic\w*)\b/i';

    public function chat(LlmRequest $request): LlmResponse
    {
        $tools = array_map(static fn ($definition): string => $definition->name, $request->tools);
        $last = $request->messages[array_key_last($request->messages)] ?? null;

        if ($last !== null && $last->role === Role::User && ($last->content[0] ?? null) instanceof ToolResultBlock) {
            return $this->answer($this->currentTurnResults($request->messages), in_array(CreateDealerLeadTool::ACTION_TYPE, $tools, true), $this->nextToolUseId($request->messages));
        }

        $text = $this->lastUserText($request->messages);
        [$name, $input] = $this->choose($text, $tools);
        if ($name === null) {
            return $this->final($this->nextToolUseId($request->messages), ['answer' => 'No tool is available to answer this.']);
        }

        return $this->response([new ToolUseBlock($this->nextToolUseId($request->messages), $name, $input)]);
    }

    /**
     * @param  list<string>  $tools
     * @return array{0: string|null, 1: array<string, mixed>}
     */
    private function choose(string $text, array $tools): array
    {
        $offered = static fn (string $name): bool => in_array($name, $tools, true);

        if ($offered(CreateDealerLeadTool::ACTION_TYPE) && ($lead = $this->leadInput($text)) !== null) {
            return [CreateDealerLeadTool::ACTION_TYPE, $lead];
        }
        if ($offered('compare_listings') && preg_match('/\bcompare\b/i', $text) === 1) {
            preg_match_all('/\b\d{1,9}\b/', $text, $found);
            $ids = array_slice(array_values(array_unique(array_map(intval(...), $found[0]))), 0, 4);
            if (count($ids) >= 2) {
                return ['compare_listings', ['ids' => $ids]];
            }
        }
        if ($offered('search_docs') && preg_match(self::POLICY_WORDS, $text) === 1) {
            return ['search_docs', ['question' => mb_substr($text, 0, self::MAX_QUERY_CHARS)]];
        }
        if ($offered('get_listing') && preg_match('/^\s*(?:(?:listing|id)\s*)?#?\s*(\d{1,9})\s*$/i', $text, $match) === 1) {
            return ['get_listing', ['id' => (int) $match[1]]];
        }
        if ($offered('search_listings')) {
            $language = LanguageDetector::detect($text);

            return ['search_listings', ['query' => mb_substr($text, 0, self::MAX_QUERY_CHARS), ...($language === Language::En ? [] : ['language' => $language->value])]];
        }

        return [null, []];
    }

    /** @return array<string, mixed>|null */
    private function leadInput(string $text): ?array
    {
        if (preg_match('/\b(contact|book|reserve)\b/i', $text) !== 1
            || preg_match('/(?:listing|id|#)\s*#?\s*(\d{1,9})/i', $text, $listing) !== 1
            || preg_match('/[\w.+-]+@[\w-]+(?:\.[\w-]+)+/u', $text, $email) !== 1) {
            return null;
        }

        $name = preg_match('/\bname[:\s]+(.+?)(?=\s*(?:,|;|\bemail\b|\bphone\b)|$)/iu', $text, $named) === 1 ? trim($named[1]) : '';
        $input = ['listing_id' => (int) $listing[1], 'contact_name' => $name !== '' ? mb_substr($name, 0, 120) : strstr($email[0], '@', true), 'email' => $email[0]];
        if (preg_match('/\bphone[:\s]+(\+?\d[\d\s().-]{1,28}\d)/i', $text, $phone) === 1) {
            $input['phone'] = $phone[1];
        }

        return $input;
    }

    /**
     * @param  list<ToolResultBlock>  $results
     * @param  string  $id  The id of the final_answer tool use.
     */
    private function answer(array $results, bool $canContact, string $id): LlmResponse
    {
        $lines = [];
        $ids = [];
        $citations = [];

        foreach ($results as $result) {
            /** @var mixed $data */
            $data = json_decode($result->content, true);
            $data = is_array($data) ? $data : [];

            if ($result->isError) {
                $lines[] = 'A tool returned an error: '.(is_string($data['error'] ?? null) ? $data['error'] : $result->content);
            } elseif (($data['status'] ?? null) === 'awaiting_user_confirmation') {
                $lines[] = 'I prepared a request to the dealer. Review it and confirm or decline it in the app; nothing has been sent.';
            } elseif (isset($data['results']) && is_array($data['results'])) {
                $lines[] = $data['results'] === [] ? 'The search found nothing.' : 'Listings found: '.$this->listingLines($data['results'], $ids);
            } elseif (isset($data['listings']) && is_array($data['listings'])) {
                $lines[] = 'Listings compared: '.$this->listingLines($data['listings'], $ids);
            } elseif (isset($data['passages']) && is_array($data['passages'])) {
                $lines[] = $data['passages'] === [] ? 'The documents have nothing on this.' : $this->passageLines($data['passages'], $citations);
            } elseif (isset($data['id'], $data['title'])) {
                $lines[] = 'Listing: '.$this->listingLines([$data], $ids);
            }
        }

        $final = ['answer' => mb_substr($lines === [] ? 'The tools returned nothing.' : implode("\n", $lines), 0, FinalAnswerSchema::MAX_ANSWER_CHARS)];
        if ($ids !== []) {
            $final['listing_ids'] = array_slice(array_values(array_unique($ids)), 0, FinalAnswerSchema::MAX_LISTING_IDS);
            if ($canContact) {
                $final['follow_up_questions'] = ['Do you want me to contact the dealer about one of these listings?'];
            }
        }
        if ($citations !== []) {
            $final['citations'] = array_slice($citations, 0, FinalAnswerSchema::MAX_CITATIONS);
        }

        return $this->final($id, $final);
    }

    /**
     * @param  array<mixed>  $listings
     * @param  list<int>  $ids  Collects the ids.
     */
    private function listingLines(array $listings, array &$ids): string
    {
        $parts = [];
        foreach ($listings as $listing) {
            if (is_array($listing) && is_int($listing['id'] ?? null)) {
                $ids[] = $listing['id'];
                $parts[] = '#'.$listing['id'].' '.$this->plain($listing['title'] ?? '');
            }
        }

        return implode('; ', $parts);
    }

    /**
     * @param  array<mixed>  $passages
     * @param  list<array{document_id: int, chunk_position: int}>  $citations  Collects the citations.
     */
    private function passageLines(array $passages, array &$citations): string
    {
        $parts = [];
        foreach ($passages as $passage) {
            if (! is_array($passage) || ! is_array($passage['citation'] ?? null)) {
                continue;
            }
            $document = $passage['citation']['document_id'] ?? null;
            $position = $passage['citation']['chunk_position'] ?? null;
            if (is_int($document) && is_int($position)) {
                $citations[] = ['document_id' => $document, 'chunk_position' => $position];
                $parts[] = mb_substr($this->plain($passage['text'] ?? ''), 0, 300);
            }
        }

        return 'From the dealer documents: '.implode(' | ', $parts);
    }

    /** A text of a tool result without the data delimiter and its escapes: what the listing or document says. */
    private function plain(mixed $text): string
    {
        $text = is_string($text) ? $text : '';

        return str_replace(['&lt;', '&gt;', '&amp;'], ['<', '>', '&'], str_replace([ToolOutput::OPEN, ToolOutput::CLOSE], '', $text));
    }

    /**
     * The tool results after the last message in which the user wrote text: what this turn's tools returned.
     *
     * @param  list<Message>  $messages
     * @return list<ToolResultBlock>
     */
    private function currentTurnResults(array $messages): array
    {
        $results = [];
        for ($i = count($messages) - 1; $i >= 0; $i--) {
            if ($this->isText($messages[$i])) {
                break;
            }
            foreach ($messages[$i]->content as $block) {
                if ($block instanceof ToolResultBlock) {
                    array_unshift($results, $block);
                }
            }
        }

        return $results;
    }

    /** @param  list<Message>  $messages */
    private function lastUserText(array $messages): string
    {
        for ($i = count($messages) - 1; $i >= 0; $i--) {
            $block = $messages[$i]->content[0] ?? null;
            if ($this->isText($messages[$i]) && $block instanceof TextBlock) {
                return $block->text;
            }
        }

        return '';
    }

    private function isText(Message $message): bool
    {
        return $message->role === Role::User && ($message->content[0] ?? null) instanceof TextBlock;
    }

    /**
     * An id that no tool use of the conversation has: the model's ids must be unique in a request.
     *
     * @param  list<Message>  $messages
     */
    private function nextToolUseId(array $messages): string
    {
        $count = 0;
        foreach ($messages as $message) {
            foreach ($message->content as $block) {
                $count += $block instanceof ToolUseBlock ? 1 : 0;
            }
        }

        return 'rule_based_'.($count + 1);
    }

    /** @param  array<string, mixed>  $input */
    private function final(string $id, array $input): LlmResponse
    {
        return $this->response([new ToolUseBlock($id, FinalAnswerSchema::TOOL_NAME, $input)]);
    }

    /** @param  list<ToolUseBlock|TextBlock>  $content */
    private function response(array $content): LlmResponse
    {
        return new LlmResponse($content, StopReason::ToolUse, new Usage(0, 0), self::MODEL);
    }
}
