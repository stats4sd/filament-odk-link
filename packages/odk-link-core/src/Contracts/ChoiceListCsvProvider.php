<?php

namespace Stats4sd\OdkLink\Core\Contracts;

/**
 * Supplies the table of a choice-list attachment (a CSV a `select_one_from_file` question reads) for one
 * form. A host implements it to filter or extend the rows for an owner; the package writes the bytes.
 *
 * It is called while the form is being built, inside a database transaction: it must not make a request to
 * another server and must not write.
 */
interface ChoiceListCsvProvider
{
    /** The table for one choice-list attachment of one form. Null leaves it to the package. */
    public function csvFor(ChoiceListCsvRequest $request): ?ChoiceListCsv;
}
