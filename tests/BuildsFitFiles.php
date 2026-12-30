<?php

namespace Tests;

use ZipArchive;

/**
 * Writes small FIT files, zipped the way Garmin sends them.
 */
trait BuildsFitFiles
{
    /** 2026-12-29 11:15:14 UTC, counted from the FIT epoch of 1989-12-31. */
    private int $fitStart = 1167477314;

    protected function zippedFit(string ...$messages): string
    {
        return $this->zip('42_ACTIVITY.fit', $this->fit(...$messages));
    }

    protected function fit(string ...$messages): string
    {
        $data = implode('', $messages);

        // The last two bytes are the checksum, which the decoder ignores.
        return pack('CCvV', 12, 0x20, 2100, strlen($data)).'.FIT'.$data."\0\0";
    }

    protected function zip(string $name, string $contents): string
    {
        $path = tempnam(sys_get_temp_dir(), 'zip');
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::OVERWRITE);
        $zip->addFromString($name, $contents);
        $zip->close();
        $bytes = file_get_contents($path);
        unlink($path);

        return $bytes;
    }

    protected function sessionMessage(int $sport): string
    {
        return $this->message(18, [[2, 'V', $this->fitStart], [5, 'C', $sport]]);
    }

    protected function recordMessage(int $second, int $heartRate = 120, int $altitude = 60, int $temperature = 22): string
    {
        return $this->message(20, [
            [253, 'V', $this->fitStart + $second],
            [3, 'C', $heartRate],
            [4, 'C', 73],
            [2, 'v', ($altitude + 500) * 5],
            [13, 'c', $temperature],
        ]);
    }

    protected function lapMessage(int $start, int $seconds, int $metres): string
    {
        return $this->message(19, [
            [2, 'V', $this->fitStart + $start],
            [8, 'V', $seconds * 1000],
            [9, 'V', $metres * 100],
            [15, 'C', 142],
            [16, 'C', 158],
            [17, 'C', 73],
            [23, 'C', 0],
            [24, 'C', 2],
        ]);
    }

    protected function activeSetMessage(int $start, int $seconds, int $repetitions, float $kilograms): string
    {
        return $this->message(225, [
            [6, 'V', $this->fitStart + $start],
            [0, 'V', $seconds * 1000],
            [5, 'C', 1],
            [3, 'v', $repetitions],
            [4, 'v', (int) ($kilograms * 16)],
            // Push-up, followed by an empty second guess.
            [7, 'v', 22, 0xFFFF],
            [8, 'v', 77, 0xFFFF],
        ]);
    }

    protected function restSetMessage(int $start, int $seconds): string
    {
        return $this->message(225, [[6, 'V', $this->fitStart + $start], [0, 'V', $seconds * 1000], [5, 'C', 0]]);
    }

    /**
     * @param  list<array<int, int|string>>  $fields  Field number, pack() format, then the values.
     */
    private function message(int $number, array $fields): string
    {
        $types = ['C' => 0x02, 'c' => 0x01, 'v' => 0x84, 'V' => 0x86];
        $definition = pack('CCCvC', 0x40, 0, 0, $number, count($fields));
        $data = "\0";

        foreach ($fields as [$field, $format]) {
            $values = array_slice(array_shift($fields), 2);
            $bytes = pack($format.'*', ...$values);
            $definition .= pack('CCC', $field, strlen($bytes), $types[$format]);
            $data .= $bytes;
        }

        return $definition.$data;
    }
}
