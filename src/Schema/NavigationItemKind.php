<?php

declare(strict_types=1);

namespace Croon\Schema;

/**
 * What an entry of the editorial menu is: a folder of other entries, a
 * model (its record list, or a singleton's record), a link, the media
 * library, which the menu places like a model, or the forms' submissions,
 * placed the same way while a package offers forms.
 */
enum NavigationItemKind: string
{
    case Folder = 'folder';
    case Model = 'model';
    case Link = 'link';
    case Media = 'media';
    case Forms = 'forms';
}
