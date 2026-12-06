<?php

namespace App\Shared\Search;

use App\Shared\DriverNotImplemented;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Laravel\Scout\Builder;
use Laravel\Scout\Engines\Engine;

/**
 * Stub: selected by SCOUT_DRIVER=elasticsearch, fails loudly when used (ADR 0022).
 */
final class ElasticsearchScoutEngine extends Engine
{
    /**
     * @phpstan-param  Collection<int, Model>  $models
     *
     * @psalm-param Collection $models
     */
    public function update($models): void
    {
        $this->fail();
    }

    /**
     * @phpstan-param  Collection<int, Model>  $models
     *
     * @psalm-param Collection $models
     */
    public function delete($models): void
    {
        $this->fail();
    }

    /**
     * @param  Builder<Model>  $builder
     */
    public function search(Builder $builder): never
    {
        $this->fail();
    }

    /**
     * @param  Builder<Model>  $builder
     */
    public function paginate(Builder $builder, $perPage, $page): never
    {
        $this->fail();
    }

    public function mapIds($results): never
    {
        $this->fail();
    }

    /**
     * @param  Builder<Model>  $builder
     */
    public function map(Builder $builder, $results, $model): never
    {
        $this->fail();
    }

    /**
     * @param  Builder<Model>  $builder
     */
    public function lazyMap(Builder $builder, $results, $model): never
    {
        $this->fail();
    }

    public function getTotalCount($results): never
    {
        $this->fail();
    }

    public function flush($model): void
    {
        $this->fail();
    }

    /**
     * @phpstan-param  array<string, mixed>  $options
     *
     * @psalm-param array $options
     */
    public function createIndex($name, array $options = []): never
    {
        $this->fail();
    }

    public function deleteIndex($name): never
    {
        $this->fail();
    }

    private function fail(): never
    {
        throw DriverNotImplemented::for('full-text search', 'elasticsearch');
    }
}
