<?php

namespace App\Import\Contracts;

/**
 * An importer whose run options depend on when they are given: they are
 * resolved once, when the upload is accepted, and the run uses them as stored,
 * however long it waits in the queue.
 */
interface ResolvesRunOptions
{
    /**
     * @param  array<string, mixed>  $options  validated run options, blanks removed
     * @return array<string, mixed>
     */
    public function resolveOptions(array $options): array;
}
