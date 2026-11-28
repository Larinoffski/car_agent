<?php

namespace App\Modules\Knowledge\Retrieval;

use Illuminate\Database\ConnectionInterface;

/**
 * Resolves the relevance rule of a golden question against the indexed documents (docs/rag.md).
 */
final class RelevantPassages
{
    public function __construct(private readonly ConnectionInterface $db) {}

    public function for(RelevanceRule $rule): RelevantSet
    {
        [$where, $bindings] = $this->conditions($rule);

        $documents = [];
        foreach ($this->db->select('SELECT d.id FROM dealer_documents AS d WHERE true'.$where.str_repeat(' AND d.body ILIKE ?', count($rule->contains)).' ORDER BY d.id', [...$bindings, ...$this->likes($rule)]) as $row) {
            /** @var object{id: int} $row */
            $documents[] = (int) $row->id;
        }

        // Ordered by document and position, so an overlapping chunk follows the chunk it overlaps.
        $groups = [];
        $group = null;
        $document = null;
        $end = 0;
        foreach ($this->db->select(
            'SELECT c.id, c.document_id, c.start_offset, c.end_offset FROM document_chunks AS c JOIN dealer_documents AS d ON d.id = c.document_id WHERE true'
            .$where.str_repeat(' AND c.content ILIKE ?', count($rule->contains)).' ORDER BY c.document_id, c.position',
            [...$bindings, ...$this->likes($rule)],
        ) as $row) {
            /** @var object{id: int, document_id: int, start_offset: int, end_offset: int} $row */
            if ($document !== (int) $row->document_id || (int) $row->start_offset >= $end) {
                $group = (int) $row->id;
                $document = (int) $row->document_id;
            }
            $end = (int) $row->end_offset;
            $groups[(int) $row->id] = $group;
        }

        /** @var array<int, int> $groups */
        return new RelevantSet($groups, $documents);
    }

    /** @return array{string, list<string|int>} */
    private function conditions(RelevanceRule $rule): array
    {
        $where = '';
        $bindings = [];
        if ($rule->dealerId !== null) {
            $where .= ' AND d.dealer_id = ?';
            $bindings[] = $rule->dealerId;
        }
        if ($rule->topic !== null) {
            $where .= ' AND d.topic = ?';
            $bindings[] = $rule->topic->value;
        }

        return [$where, $bindings];
    }

    /** @return list<string> */
    private function likes(RelevanceRule $rule): array
    {
        return array_map(static fn (string $phrase): string => '%'.addcslashes($phrase, '\\%_').'%', $rule->contains);
    }
}
