<?php
declare(strict_types=1);

namespace Mage\Support;

use Illuminate\Support\LazyCollection;

/**
 * CSV files with the names of the columns in the first line
 */
class Csv
{
    /**
     * Rows as ['sku' => 'cup', 'price' => '5']; a big file is not loaded into the memory
     */
    public static function read(string $file, string $separator = ','): LazyCollection
    {
        if (!is_file($file) || !is_readable($file)) {
            throw new \InvalidArgumentException(sprintf('The file %s cannot be read', $file));
        }

        return LazyCollection::make(static function () use ($file, $separator) {
            $stream = fopen($file, 'rb');
            try {
                $names = fgetcsv($stream, null, $separator, '"', '');
                if (!$names) {
                    return;
                }
                $names[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string)$names[0]);
                $line = 1;
                while (($row = fgetcsv($stream, null, $separator, '"', '')) !== false) {
                    $line++;
                    if ($row === [null]) {
                        continue;
                    }
                    if (count($row) !== count($names)) {
                        throw new \UnexpectedValueException(sprintf(
                            'Row %d of %s has %d values, the first line has %d',
                            $line,
                            basename($file),
                            count($row),
                            count($names)
                        ));
                    }
                    yield array_combine($names, $row);
                }
            } finally {
                fclose($stream);
            }
        });
    }

    /**
     * @param iterable $rows arrays, or models of Magento together with $columns
     * @param string[]|null $columns the keys of the first row by default
     * @return int number of rows
     */
    public static function write(string $file, iterable $rows, ?array $columns = null, string $separator = ','): int
    {
        $stream = @fopen($file, 'wb') ?: throw new \InvalidArgumentException(sprintf('The file %s cannot be written', $file));
        $number = 0;
        try {
            foreach ($rows as $row) {
                $row = $row instanceof \Magento\Framework\DataObject ? $row->getData() : (array)$row;
                $columns ??= array_keys($row);
                if ($number++ === 0) {
                    fputcsv($stream, $columns, $separator, '"', '');
                }
                fputcsv(
                    $stream,
                    array_map(static fn ($name) => is_array($row[$name] ?? '') ? json_encode($row[$name]) : $row[$name] ?? '', $columns),
                    $separator,
                    '"',
                    ''
                );
            }
        } finally {
            fclose($stream);
        }

        return $number;
    }
}
