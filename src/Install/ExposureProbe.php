<?php

declare(strict_types=1);

namespace Croon\Install;

use Croon\Paths;

/**
 * Lets the installer check, from the browser, that private folders are not
 * served. Web servers that ignore .htaccess (nginx, for instance) would
 * otherwise expose the database and the source code. It also checks the
 * public `media/` folder, where uploads land: a PHP file there must not run,
 * and an HTML file must not be served, so a file that slipped past the
 * upload checks could never become a script or a page of the site.
 */
final readonly class ExposureProbe
{
    private const string FILE = 'exposure-probe.txt';

    private const string CONTENTS = "Croon exposure probe: this file must not be reachable from the web.\n";

    /** Prints its marker only when PHP runs it: the marker never appears in the file as written. */
    private const string MEDIA_PHP = "<?php echo 'Croon media probe: ' . 'PHP ran.';\n";

    private const string MEDIA_PHP_MARKER = 'Croon media probe: PHP ran.';

    private const string MEDIA_HTML = "<!doctype html><p>Croon media probe: HTML served.</p>\n";

    private const string MEDIA_HTML_MARKER = 'Croon media probe: HTML served.';

    public function __construct(private Paths $paths) {}

    /**
     * Writes the probe file and returns the paths, relative to the
     * installation URL, that must not be reachable, each with a text that
     * only the real file contains. Matching on content rather than on the
     * status code avoids false alarms from servers whose error pages answer
     * 200.
     *
     * @return list<array{path: string, marker: string}>
     */
    public function prepare(): array
    {
        $file = $this->paths->storage(self::FILE);

        if (! is_file($file) && is_writable($this->paths->storage())) {
            file_put_contents($file, self::CONTENTS);
        }

        $paths = [
            ['path' => 'storage/' . self::FILE, 'marker' => trim(self::CONTENTS)],
            ['path' => 'src/.htaccess', 'marker' => 'Require all denied'],
            ['path' => 'src/Application.php', 'marker' => 'namespace Croon;'],
        ];

        // Without a writable media folder the installer warns about it; there is nothing to probe.
        foreach ([[self::MEDIA_PHP, 'php', self::MEDIA_PHP_MARKER], [self::MEDIA_HTML, 'html', self::MEDIA_HTML_MARKER]] as [$contents, $extension, $marker]) {
            $file = $this->paths->media('exposure-probe.' . $extension);

            if (is_file($file) || (is_dir($this->paths->media()) && is_writable($this->paths->media()) && file_put_contents($file, $contents) !== false)) {
                $paths[] = ['path' => 'media/exposure-probe.' . $extension, 'marker' => $marker];
            }
        }

        return $paths;
    }

    public function remove(): void
    {
        foreach ([$this->paths->storage(self::FILE), $this->paths->media('exposure-probe.php'), $this->paths->media('exposure-probe.html')] as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
    }
}
