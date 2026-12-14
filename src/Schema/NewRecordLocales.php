<?php

declare(strict_types=1);

namespace Croon\Schema;

/**
 * The languages a new record of a model starts with: every language of the
 * project, following the ones added later too (`all`), or only the primary
 * one (`primary`), for content that is translated record by record.
 */
enum NewRecordLocales: string
{
    case All = 'all';
    case Primary = 'primary';
}
