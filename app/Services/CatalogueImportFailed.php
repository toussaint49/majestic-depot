<?php

namespace App\Services;

use RuntimeException;

/** Import refusé : aucune ligne enregistrée. */
class CatalogueImportFailed extends RuntimeException
{
    public function __construct(public readonly array $report)
    {
        parent::__construct("Import annulé, aucune ligne n'a été enregistrée :\n".implode("\n", $report['errors']));
    }
}
