<?php

declare(strict_types=1);

namespace TechRaysLabs\DebtTracker\Analyzers;

/**
 * Method execution data read from a Clover XML coverage report.
 */
class CloverReport
{
    /** @param array<string, array<string, bool>> $files Report file path => method name => executed. */
    private function __construct(private readonly array $files, private readonly string $projectRoot) {}

    /**
     * Returns null when the report is unreadable or is not Clover XML.
     */
    public static function load(string $path, string $projectRoot): ?self
    {
        if (! is_file($path) || ! is_readable($path)) {
            return null;
        }

        $previous = libxml_use_internal_errors(true);
        $xml = simplexml_load_file($path, options: LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        if ($xml === false) {
            return null;
        }

        $files = [];

        foreach ($xml->xpath('//file') ?: [] as $file) {
            $methods = [];

            foreach ($file->xpath('line[@type="method"]') ?: [] as $line) {
                $name = (string) $line['name'];
                // shortcut: same-named methods of two classes in one file share a row; key by class if that bites.
                $methods[$name] = ($methods[$name] ?? false) || (int) $line['count'] > 0;
            }

            $files[str_replace('\\', '/', (string) $file['name'])] = $methods;
        }

        return $files === [] ? null : new self($files, rtrim(str_replace('\\', '/', $projectRoot), '/'));
    }

    /**
     * Returns the file's methods (name => executed), or null when the report does not list the file.
     *
     * @return array<string, bool>|null
     */
    public function methods(string $filePath): ?array
    {
        $filePath = str_replace('\\', '/', $filePath);

        if (isset($this->files[$filePath])) {
            return $this->files[$filePath];
        }

        if (! str_starts_with($filePath, $this->projectRoot.'/')) {
            return null;
        }

        // The report may come from another machine: match on the path below the project root.
        $suffix = substr($filePath, strlen($this->projectRoot));
        $match = null;

        foreach (array_keys($this->files) as $reported) {
            // The shortest wins, so a nested module with the same relative path does not shadow the root file.
            if (str_ends_with($reported, $suffix) && ! $this->belongsElsewhere($reported, $suffix)
                && ($match === null || strlen($reported) < strlen($match))) {
                $match = $reported;
            }
        }

        return $match === null ? null : $this->files[$match];
    }

    /** Whether a longer tail of the reported path is another file of this project (a module's copy). */
    private function belongsElsewhere(string $reported, string $suffix): bool
    {
        $head = substr($reported, 0, -strlen($suffix));
        $tail = $suffix;

        while (($slash = strrpos($head, '/')) !== false) {
            $tail = substr($head, $slash).$tail;
            $head = substr($head, 0, $slash);

            if (is_file($this->projectRoot.$tail)) {
                return true;
            }
        }

        return false;
    }
}
