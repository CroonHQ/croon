<?php

declare(strict_types=1);

namespace Croon\Operations\Schema;

use Croon\Content\RecordRepository;
use Croon\Jobs\ConvertingModels;
use Croon\Operations\Description;
use Croon\Operations\Destructive;
use Croon\Operations\OperationContext;
use Croon\Operations\Shape;
use Croon\Schema\Locale;
use Croon\Schema\Locales;
use Croon\Schema\Schema;
use Croon\Schema\SchemaEditor;
use Croon\Schema\SchemaFiles;
use Croon\Schema\SchemaReader;
use Croon\Validation\ValidationFailed;

/**
 * Sets the content languages, the primary one first: `locales`, a list of
 * `{code, name, status}`. The primary language must be public. Making a
 * language public is never refused: `locales.check` tells beforehand which
 * published records lack required values in it. Languages decide how
 * values move when translation is turned on or off, so they wait while a
 * conversion rewrites values, and make checks of translation changes stale.
 * Records whose versions differ only in languages are pending or not by
 * the project's languages, so their pending state is stored again.
 */
final readonly class UpdateLocales extends SchemaChange implements Destructive
{
    public function __construct(
        SchemaEditor $editor,
        SchemaReader $reader,
        private SchemaFiles $files,
        private ConvertingModels $converting,
        private RecordRepository $records,
    ) {
        parent::__construct($editor, $reader);
    }

    public function name(): string
    {
        return 'locales.update';
    }

    public function describe(): Description
    {
        return new Description(
            'Sets the content languages, the primary one first, and returns them; the primary language must be public. `locales.check` tells beforehand what making a language public would show.',
            Shape::object([
                'locales' => Shape::list('The languages, the primary one first, at most 20.', Shape::object([
                    'code' => Shape::string('Language code, such as `en` or `pt-BR`.'),
                    'name' => Shape::string('Name of the language shown on sites, one line.', maxLength: 50),
                    'status' => Shape::enum('Whether sites serve the language.', ['public', 'hidden']),
                ])),
            ]),
        );
    }

    public function consequence(object $input, OperationContext $context): string
    {
        assert($input instanceof LocalesInput);
        $current = array_column($this->files->load()->locales, null, 'code');
        $next = array_column($input->locales, null, 'code');
        $removed = array_values(array_diff_key($current, $next));
        $added = array_values(array_diff_key($next, $current));
        $changes = [];

        if ($removed !== []) {
            $changes[] = 'remove ' . self::languages($removed);
        }

        if ($added !== []) {
            $changes[] = 'add ' . self::languages($added);
        }

        if (array_key_first($next) !== array_key_first($current)) {
            $changes[] = sprintf('make %s the primary language', array_key_first($next));
        }

        foreach ($next as $code => $locale) {
            if (isset($current[$code]) && $current[$code]->status !== $locale->status) {
                $changes[] = sprintf('make %s %s', $code, $locale->status->value);
            }
        }

        if ($changes === []) {
            return 'change the details of the project\'s languages';
        }

        $last = array_pop($changes);

        return $changes === [] ? $last : implode(', ', $changes) . ' and ' . $last;
    }

    public function parse(array $input): LocalesInput
    {
        $locales = Locales::parse($input['locales'] ?? null);

        if ($locales === null || array_keys($input) !== ['locales']) {
            throw new ValidationFailed(['locales' => 'invalid']);
        }

        return new LocalesInput($locales);
    }

    public function execute(object $input, OperationContext $context): array
    {
        assert($input instanceof LocalesInput);
        $this->converting->beforeLocalesChange();
        $schema = $this->editor->change(static fn(Schema $schema): Schema => $schema->withLocales($input->locales));
        $this->records->refreshPending($schema);

        return ['locales' => $input->locales];
    }

    /**
     * @param  non-empty-list<Locale>  $locales
     */
    private static function languages(array $locales): string
    {
        return (count($locales) === 1 ? 'the language ' : 'the languages ') . implode(', ', array_map(
            static fn(Locale $locale): string => sprintf('%s (%s)', $locale->code, $locale->name),
            $locales,
        ));
    }
}
