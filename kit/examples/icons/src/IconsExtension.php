<?php

declare(strict_types=1);

namespace Acme\Icons;

use Acme\Icons\Operations\DeleteIcon;
use Acme\Icons\Operations\GetIconSettings;
use Acme\Icons\Operations\ListIcons;
use Acme\Icons\Operations\SaveIcon;
use Acme\Icons\Operations\UpdateIconSettings;
use Croon\Extension\Extension;
use Croon\Extension\Registry;

/**
 * The site's own icon set: a table of its icons, the operations that list,
 * save, and delete them and keep the set's settings, a field type whose
 * value is one of the icons, and the panel code that edits all of it.
 * Croon Pro loads it from `extensions/icons/`.
 */
final readonly class IconsExtension implements Extension
{
    public function register(Registry $registry): void
    {
        $registry->addMigration(new CreateIconsTable());
        $registry->addOperation(new ListIcons());
        $registry->addOperation(new SaveIcon());
        $registry->addOperation(new DeleteIcon());
        $registry->addOperation(new GetIconSettings());
        $registry->addOperation(new UpdateIconSettings());
        $registry->addFieldType(new IconType());
        $registry->addPanelModule('extensions/icons/panel/main.js');
    }
}
