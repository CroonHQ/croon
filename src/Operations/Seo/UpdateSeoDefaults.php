<?php

declare(strict_types=1);

namespace Croon\Operations\Seo;

use Croon\Auth\Permission;
use Croon\Config\Environment;
use Croon\Operations\Description;
use Croon\Operations\Operation;
use Croon\Operations\OperationContext;
use Croon\Operations\Shape;
use Croon\Schema\LiveSchema;
use Croon\Seo\SeoDefaultsEditor;
use Croon\Seo\SeoLocaleDefaults;
use Croon\Seo\SeoValue;
use Croon\Seo\WebAddress;
use Croon\Validation\ValidationFailed;

/**
 * Changes the project's SEO defaults (see `SeoDefaultsEditor`): any of
 * `locales` (by language: `siteName`, `titleSuffix`, `title`,
 * `description`, `image`), `favicon`, `appleTouchIcon`, `siteUrl`, `noIndex`, `twitter`,
 * `facebookAppId`, and `profiles`. They live
 * in the database, so they change while the structure is locked. Admins
 * only. Answers as `seo.defaults.get`.
 */
final readonly class UpdateSeoDefaults implements Operation
{
    public function __construct(
        private SeoDefaultsEditor $seo,
        private LiveSchema $schema,
        private Environment $environment,
    ) {}

    public function name(): string
    {
        return 'seo.defaults.update';
    }

    public function permission(): Permission
    {
        return Permission::ManageProject;
    }

    public function changesData(): bool
    {
        return true;
    }

    public function describe(): Description
    {
        return new Description(
            'Changes the project\'s SEO defaults; keys left out keep their value, and a language set to null in `locales` loses its defaults. Texts are trimmed and kept on one line, and an empty one is no value.',
            Shape::object([
                'locales' => Shape::map(
                    'Defaults by language code; a language sent replaces that language\'s defaults as a whole, and null removes them.',
                    Shape::object([
                        'siteName' => Shape::string('Name of the site.', maxLength: SeoLocaleDefaults::SITE_NAME_MAX_LENGTH)->optional(),
                        'titleSuffix' => Shape::string('Text added after page titles.', maxLength: SeoLocaleDefaults::TITLE_SUFFIX_MAX_LENGTH)->optional(),
                        'title' => Shape::string('Default page title.', maxLength: SeoValue::TITLE_MAX_LENGTH)->optional(),
                        'description' => Shape::string('Default page description.', maxLength: SeoValue::DESCRIPTION_MAX_LENGTH)->optional(),
                        'image' => Shape::uuid('ID of the media asset used as sharing image; not an SVG.')->optional(),
                    ])->nullable(),
                )->optional(),
                'favicon' => Shape::uuid('ID of the media asset used as favicon, a square image, or null for none.')->nullable()->optional(),
                'appleTouchIcon' => Shape::uuid('ID of the media asset used as Apple touch icon, a large enough square image, or null for none.')->nullable()->optional(),
                'siteUrl' => Shape::string('Address of the site without query or fragment, or null for none.', maxLength: WebAddress::MAX_LENGTH)->nullable()->optional(),
                'noIndex' => Shape::boolean('True keeps the site out of search results; null follows the environment.')->nullable()->optional(),
                'twitter' => Shape::string('Twitter handle of the site such as `@croon`, or null for none.', maxLength: 16)->nullable()->optional(),
                'facebookAppId' => Shape::string('Facebook app ID, or null for none.', maxLength: 20)->nullable()->optional(),
                'profiles' => Shape::list('Addresses of the site\'s social profiles, at most 20, without duplicates.', Shape::string('Profile address.', maxLength: WebAddress::MAX_LENGTH))->optional(),
            ]),
        );
    }

    public function parse(array $input): UpdateSeoDefaultsInput
    {
        $unknown = array_diff(array_map(strval(...), array_keys($input)), SeoDefaultsEditor::KEYS);

        if ($unknown !== []) {
            throw new ValidationFailed(array_fill_keys($unknown, 'unknown'));
        }

        return new UpdateSeoDefaultsInput($input);
    }

    public function execute(object $input, OperationContext $context): array
    {
        assert($input instanceof UpdateSeoDefaultsInput);

        return SeoDefaultsAnswer::of($this->seo->update($input->changes, $this->schema->load(), $context->actor->id), $this->environment);
    }
}
