<?php

namespace Stats4sd\OdkLink\Core\Tests\Support;

use Stats4sd\OdkLink\Core\Contracts\ChoiceListCsv;
use Stats4sd\OdkLink\Core\Contracts\ChoiceListCsvProvider;
use Stats4sd\OdkLink\Core\Contracts\ChoiceListCsvRequest;

/** A host's CSV provider for a test: answers with the table it was given, or with nothing. */
class FixedChoiceListCsv implements ChoiceListCsvProvider
{
    /** @var list<ChoiceListCsvRequest> */
    public array $requests = [];

    public function __construct(public ?ChoiceListCsv $table = null) {}

    /** Binds an instance as the host's provider and returns it. */
    public static function install(?ChoiceListCsv $table = null): self
    {
        $provider = new self($table);
        app()->instance(ChoiceListCsvProvider::class, $provider);

        return $provider;
    }

    public function csvFor(ChoiceListCsvRequest $request): ?ChoiceListCsv
    {
        $this->requests[] = $request;

        return $this->table;
    }
}
