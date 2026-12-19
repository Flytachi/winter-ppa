<?php

declare(strict_types=1);

namespace Flytachi\Winter\Ppa\Mapping\Structure;

final class NameValidator
{
    public static function validate(string $name, int $maxLength = 63): void
    {
        if (empty($name)) {
            throw new \InvalidArgumentException("Name cannot be empty.");
        }

        // Basic validation: starts with a letter or underscore, contains only letters, numbers, underscores
        if (!preg_match("/^[a-zA-Z_][a-zA-Z0-9_]*$/", $name)) {
            throw new \InvalidArgumentException(
                "Invalid name format: '{$name}'. Names must start with a letter or "
                . "underscore and contain only letters, numbers, and underscores."
            );
        }

        if (strlen($name) > $maxLength) {
            throw new \InvalidArgumentException("Name '{$name}' exceeds maximum length of {$maxLength} characters.");
        }
    }

    /**
     * A generated name brought inside the server's identifier limit — 63 bytes on PostgreSQL,
     * 64 elsewhere.
     *
     * PostgreSQL does not refuse a longer name: it cuts it at 63 and says nothing, so the
     * object is made under a name the model does not have, and the check after a version
     * fails it. MySQL refuses it outright. A name over the limit keeps its start and ends
     * with the crc32b of the whole name, so two long names that share their first 54 bytes
     * stay apart. A name within the limit is returned as it is.
     */
    public static function fit(string $name, string $dialect): string
    {
        $limit = $dialect === 'pgsql' ? 63 : 64;
        if (strlen($name) <= $limit) {
            return $name;
        }
        // crc32b is 8 hex chars; with the underscore the name fills the limit exactly.
        $suffix = '_' . hash('crc32b', $name);

        return substr($name, 0, $limit - strlen($suffix)) . $suffix;
    }
}
