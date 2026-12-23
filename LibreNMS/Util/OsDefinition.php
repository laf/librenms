<?php

declare(strict_types=1);

/**
 * OsDefinition.php
 *
 * Load OS definitions, merged over the shared definition of their OS group.
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 *
 * @link       https://www.librenms.org
 */

namespace LibreNMS\Util;

use Symfony\Component\Yaml\Yaml;

class OsDefinition
{
    /**
     * Load every OS detection definition in the directory, each merged over its group definition.
     *
     * @return array<string, array<string, mixed>|null> OS name => definition
     */
    public static function loadAllDetection(string $directory): array
    {
        $definitions = [];
        $groups = [];

        foreach (glob("$directory/*.yaml") ?: [] as $file) {
            $definition = Yaml::parseFile($file);
            $group = $definition['group'] ?? null;

            if ($group !== null) {
                $groups[$group] ??= self::parse("$directory/groups/$group.yaml");
                $definition = self::merge($groups[$group], $definition);
            }

            $definitions[basename($file, '.yaml')] = $definition;
        }

        return $definitions;
    }

    /**
     * Load the discovery definition of an OS, merged over its group definition.
     *
     * @return array<string, mixed>
     */
    public static function loadDiscovery(string $directory, string $os, ?string $group): array
    {
        $definition = self::parse("$directory/$os.yaml");

        if ($group === null || $group === '') {
            return $definition;
        }

        return self::merge(self::parse("$directory/groups/$group.yaml"), $definition);
    }

    /**
     * Merge two definitions, the override taking precedence.
     * Maps merge key by key and lists are combined, see mergeLists().
     * The override replaces single values.
     *
     * @param  array<array-key, mixed>  $base
     * @param  array<array-key, mixed>  $override
     * @return array<array-key, mixed>
     */
    public static function merge(array $base, array $override): array
    {
        if ($override === []) {
            return $base;
        }

        if ($base === []) {
            return $override;
        }

        if (array_is_list($base) && array_is_list($override)) {
            return self::mergeLists($base, $override);
        }

        if (array_is_list($base) || array_is_list($override)) {
            return $override;
        }

        foreach ($override as $key => $value) {
            $base[$key] = is_array($value) && is_array($base[$key] ?? null)
                ? self::merge($base[$key], $value)
                : $value;
        }

        return $base;
    }

    /**
     * Combine two lists: the override entries first, so they win where the first match is used,
     * then the base entries the override does not replace. Entries are the same when they
     * identify the same sensor (see entryKey()) or are identical.
     *
     * @param  list<mixed>  $base
     * @param  list<mixed>  $override
     * @return list<mixed>
     */
    private static function mergeLists(array $base, array $override): array
    {
        $overrideKeys = array_map(self::entryKey(...), $override);
        $remaining = array_filter($base, fn ($entry): bool => ! in_array(self::entryKey($entry), $overrideKeys, true));

        return [...$override, ...$remaining];
    }

    /**
     * Identify a list entry. An entry with a num_oid is identified by the num_oid together with
     * its index and state_name, because several sensors can share one num_oid.
     */
    private static function entryKey(mixed $entry): string
    {
        if (is_array($entry) && isset($entry['num_oid']) && is_string($entry['num_oid'])) {
            return 'sensor:' . serialize([
                $entry['num_oid'],
                $entry['index'] ?? null,
                $entry['state_name'] ?? null,
            ]);
        }

        return 'entry:' . serialize($entry);
    }

    /**
     * @return array<string, mixed>
     */
    private static function parse(string $file): array
    {
        return is_file($file) ? (Yaml::parseFile($file) ?? []) : [];
    }
}
