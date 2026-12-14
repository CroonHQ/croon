<?php

declare(strict_types=1);

namespace Croon\Tests\Support;

use Croon\Application;
use Croon\Config\Config;
use Croon\Config\ConfigFile;
use Croon\Config\UpdateConfig;
use Croon\Extension\Contract;
use Croon\Paths;
use Croon\Update\ReleaseSignature;

/**
 * A Pro package installed in a test installation, signed with a key made
 * for the test that the installation's config.php trusts (unless told
 * not to). Its entry registers the test package's field types and its
 * panel code; `$register` replaces what it registers, as PHP code,
 * `$extensions` is the PHP code of the extensions it brings (a list of
 * `InstalledExtension`), and without `$isExtension` the entry is a plain
 * class.
 */
final readonly class FakePro
{
    /**
     * @param  non-empty-string  $secretKey
     */
    private function __construct(
        public string $entry,
        public string $secretKey,
    ) {}

    /**
     * @param  array<string, mixed>  $manifest  what replaces or adds to the signed payload
     */
    public static function install(
        Paths $paths,
        array $manifest = [],
        bool $trusted = true,
        string $register = '(new \Croon\Tests\Support\RatingPackage\RatingPackage())->register($registry); $registry->addPanelModule(\'pro/panel/main.js\');',
        bool $isExtension = true,
        string $extensions = '[]',
    ): self {
        $secretKey = sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair());
        $class = 'Pro' . bin2hex(random_bytes(6));
        $entry = "Croon\\Pro\\{$class}";
        $implements = $isExtension ? ' implements \\Croon\\Extension\\Extension, \\Croon\\Extension\\LoadsExtensions' : '';
        mkdir($paths->pro('src'), recursive: true);
        mkdir($paths->pro('panel'), recursive: true);
        file_put_contents($paths->pro("src/{$class}.php"), <<<PHP
            <?php

            declare(strict_types=1);

            namespace Croon\\Pro;

            final class {$class}{$implements}
            {
                public function register(\\Croon\\Extension\\Registry \$registry): void
                {
                    {$register}
                }

                public function extensions(): array
                {
                    return {$extensions};
                }
            }
            PHP);
        file_put_contents($paths->pro('panel/main.js'), "export function register() {}\n");
        $files = [];

        foreach (["src/{$class}.php", 'panel/main.js'] as $path) {
            $files[$path] = [(string) hash_file('sha256', $paths->pro($path)), (int) filesize($paths->pro($path))];
        }

        $payload = json_encode($manifest + [
            'product' => 'croon-pro',
            'version' => '1.2.0',
            'contract' => Contract::version(),
            'requires' => Application::VERSION,
            'entry' => $entry,
            'files' => $files,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        file_put_contents($paths->pro('manifest.json'), ReleaseSignature::sign($payload, $secretKey));

        if ($trusted) {
            $file = new ConfigFile($paths->config());
            $config = $file->read();
            $file->write(new Config($config->installationId, $config->environment, $config->schemaEditing, $config->secret, $config->database, new UpdateConfig($config->updates->feed, [...$config->updates->keys, base64_encode(sodium_crypto_sign_publickey_from_secretkey($secretKey))])));
        }

        return new self($entry, $secretKey);
    }

    /**
     * The path inside `pro/` of the entry's class file.
     */
    public function entryFile(): string
    {
        return 'src/' . substr($this->entry, strlen('Croon\\Pro\\')) . '.php';
    }
}
