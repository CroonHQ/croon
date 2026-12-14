<?php

declare(strict_types=1);

namespace Croon\Schema;

/**
 * What a pending change does, as the admin API names it (see
 * `PendingChange`).
 */
enum PendingChangeKind: string
{
    case LocaleAdded = 'locale.added';
    case LocaleRemoved = 'locale.removed';
    case LocaleChanged = 'locale.changed';
    case PrimaryLocaleChanged = 'locale.primaryChanged';
    case LocalesReordered = 'locales.reordered';
    case ModelAdded = 'model.added';
    case ModelRemoved = 'model.removed';
    case ModelChanged = 'model.changed';
    case FieldAdded = 'field.added';
    case FieldRemoved = 'field.removed';
    case FieldChanged = 'field.changed';
    case NavigationChanged = 'navigation.changed';
    case ModelOrderChanged = 'modelOrder.changed';
}
