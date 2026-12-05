<?php

declare(strict_types=1);

namespace Eyp\Opc;

final class PartName
{
    public static function assertSupported(string $name): void
    {
        if (
            $name === '' || str_starts_with($name, '/') || str_ends_with($name, '/')
            || preg_match('//u', $name) !== 1
            || preg_match('/[^\\x{20}-\\x{D7FF}\\x{E000}-\\x{FFFD}\\x{10000}-\\x{10FFFF}]/u', $name) === 1
            || preg_match('/[\\x00-\\x20\\x7f\\\\?#%]/', $name) === 1
            || preg_match('/^[a-z][a-z0-9+.-]*:/i', $name) === 1
        ) {
            throw new OpcException('Unsupported or unsafe part name: ' . $name);
        }
        foreach (explode('/', $name) as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                throw new OpcException('Unsupported or unsafe part name: ' . $name);
            }
        }
    }
}
