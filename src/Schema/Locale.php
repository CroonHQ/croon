<?php

declare(strict_types=1);

namespace Croon\Schema;

use JsonSerializable;

/**
 * A content language: its BCP 47 code (`ca`, `pt-BR`), the name editors and
 * language switchers show, and whether sites can read it yet.
 */
final readonly class Locale implements JsonSerializable
{
    public function __construct(
        public string $code,
        public string $name,
        public LocaleStatus $status = LocaleStatus::Public,
    ) {}

    public function isPublic(): bool
    {
        return $this->status === LocaleStatus::Public;
    }

    /**
     * @return array{code: string, name: string, status: string}
     */
    public function jsonSerialize(): array
    {
        return ['code' => $this->code, 'name' => $this->name, 'status' => $this->status->value];
    }
}
