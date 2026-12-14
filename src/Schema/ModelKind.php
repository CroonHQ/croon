<?php

declare(strict_types=1);

namespace Croon\Schema;

/**
 * Collection: many records (News). Singleton: exactly one (Home, Settings).
 * Block: reusable sections placed inside block fields (Hero, FAQ). Form:
 * what a site's visitors send (Contact), whose records are their
 * submissions; a package enables creating forms (Pro does), but form
 * models in the schema files are always read and kept.
 */
enum ModelKind: string
{
    case Collection = 'collection';
    case Singleton = 'singleton';
    case Block = 'block';
    case Form = 'form';

    /**
     * The kinds every installation may create; others need a package
     * that enables them (`Registry::enableModelKind()`).
     *
     * @return non-empty-list<self>
     */
    public static function core(): array
    {
        return [self::Collection, self::Singleton, self::Block];
    }

    /**
     * Whether its records are submissions: personal data sent from a
     * site, never edited, published, served, or listed with content. Every
     * place that serves or lists content asks this, so a form's
     * submissions never leak, whether or not the package that enables
     * forms is loaded.
     */
    public function holdsSubmissions(): bool
    {
        return $this === self::Form;
    }

    /**
     * Whether it is a collection or a singleton: a model whose records
     * are content, edited by editors, published, and served to sites.
     */
    public function holdsContent(): bool
    {
        return $this === self::Collection || $this === self::Singleton;
    }
}
