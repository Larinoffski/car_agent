<?php

namespace App\Modules\Knowledge\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Knowledge\Enums\DocumentTopic;
use App\Modules\Knowledge\Enums\RetrievalMode;
use App\Modules\Knowledge\Http\Requests\KnowledgeSearchRequest;
use App\Modules\Knowledge\Http\Resources\PassageResource;
use App\Modules\Knowledge\Retrieval\Retriever;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class KnowledgeSearchController extends Controller
{
    public function __invoke(KnowledgeSearchRequest $request, Retriever $retriever): AnonymousResourceCollection
    {
        $mode = $request->enum('mode', RetrievalMode::class) ?? RetrievalMode::Hybrid;

        $passages = $retriever->retrieve(
            $request->string('q')->toString(),
            $request->filled('limit') ? $request->integer('limit') : 5,
            $request->filled('dealer_id') ? $request->integer('dealer_id') : null,
            $request->enum('topic', DocumentTopic::class),
            $mode,
        );

        return PassageResource::collection($passages)->additional(['meta' => ['mode' => $mode->value]]);
    }
}
