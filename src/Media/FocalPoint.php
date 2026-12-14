<?php

declare(strict_types=1);

namespace Croon\Media;

/**
 * The point of an image that crops keep in view, as fractions of its width
 * and height from the top left corner (0 to 1). Without one, crops keep
 * the centre.
 */
final readonly class FocalPoint
{
    public function __construct(
        public float $x,
        public float $y,
    ) {}

    public static function center(): self
    {
        return new self(0.5, 0.5);
    }

    /**
     * A focal point from input or storage: `{x, y}`, each a number from 0 to
     * 1; null when it is anything else.
     */
    public static function from(mixed $value): ?self
    {
        if (! is_array($value) || array_keys($value) !== ['x', 'y']) {
            return null;
        }

        $x = self::fraction($value['x']);
        $y = self::fraction($value['y']);

        return $x === null || $y === null ? null : new self($x, $y);
    }

    private static function fraction(mixed $value): ?float
    {
        return (is_int($value) || is_float($value)) && $value >= 0 && $value <= 1 ? round((float) $value, 4) : null;
    }

    /**
     * @return array{x: float, y: float}
     */
    public function toArray(): array
    {
        return ['x' => $this->x, 'y' => $this->y];
    }
}
