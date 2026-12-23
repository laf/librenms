<?php

declare(strict_types=1);

/**
 * YamlSchemaTest.php
 *
 * Verifies yaml files conform to the schema definitions
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 *
 * @link       https://www.librenms.org
 *
 * @copyright  2016 Neil Lathwood
 * @author     Neil Lathwood <librenms+n@laf.io>
 */

namespace LibreNMS\Tests\Unit;

use Illuminate\Support\Str;
use JsonSchema\Constraints\Constraint;
use JsonSchema\Exception\JsonDecodingException;
use JsonSchema\Exception\ValidationException;
use JsonSchema\Validator;
use LibreNMS\Tests\TestCase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\ExpectationFailedException;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

#[Group('yaml')]
final class YamlSchemaTest extends TestCase
{
    /**
     * @var string[]
     */
    private array $excluded = [
        '/os_detection/default.yaml',
        '/os_detection/generic.yaml',
        '/os_detection/ping.yaml',
    ];

    public function testConfigSchema(): void
    {
        $error = $this->validateFileAgainstSchema(resource_path('definitions/config_definitions.json'), resource_path('definitions/schema/config_schema.json'), new Validator);

        $this->assertNull($error, (string) $error);
    }

    #[TestDox('OS definition schema')]
    public function testOSDefinitionSchema(): void
    {
        $this->validateYamlFilesAgainstSchema(resource_path('definitions/os_detection'), resource_path('definitions/schema/os_schema.json'));
    }

    #[TestDox('OS match filename')]
    public function testOSMatchFilename(): void
    {
        foreach ($this->listFiles(resource_path('definitions/os_detection/*.yaml')) as $filename => $file) {
            $this->assertEquals(
                Yaml::parseFile($file)['os'],
                substr((string) $filename, 0, -5),
                "Parameter 'os' doesn't match the filename $filename"
            );
        }
    }

    public function testDiscoveryDefinitionSchema(): void
    {
        $this->validateYamlFilesAgainstSchema(resource_path('definitions/os_discovery'), resource_path('definitions/schema/discovery_schema.json'));
    }

    #[TestDox('OS group detection definitions')]
    public function testOSGroupDetectionDefinitions(): void
    {
        // settings that identify a single OS must not be shared by a group
        $osOnly = ['os' => 'group', 'text' => 'Group', 'discovery' => [['sysObjectID' => ['.1.3.6.1.4.1.1']]], 'group' => 'group'];
        $schema = (object) ['$ref' => 'file://' . resource_path('definitions/schema/os_schema.json')];
        $errors = [];

        foreach ($this->listFiles(resource_path('definitions/os_detection/groups/*.yaml')) as $filename => $file) {
            $definition = Yaml::parseFile($file);

            foreach (array_keys(array_intersect_key($definition, $osOnly)) as $key) {
                $errors[] = "Group $filename must not set '$key'";
            }

            // a group is a partial definition, fill in the settings the schema requires
            $data = array_merge(['type' => 'network'], $definition, $osOnly);
            $validator = new Validator;
            $validator->validate($data, $schema, Constraint::CHECK_MODE_TYPE_CAST);
            foreach ($validator->getErrors() as $error) {
                $errors[] = "Group $filename [{$error['property']}] {$error['message']}";
            }
        }

        $this->assertEmpty($errors, implode("\n", $errors));
    }

    public function testOSGroupDiscoveryDefinitionSchema(): void
    {
        $this->validateYamlFilesAgainstSchema(resource_path('definitions/os_discovery/groups'), resource_path('definitions/schema/discovery_schema.json'));
    }

    #[TestDox('OS group definitions are used by an OS')]
    public function testOSGroupDefinitionsAreUsed(): void
    {
        $groups = [];
        foreach ($this->listFiles(resource_path('definitions/os_detection/*.yaml')) as $file) {
            $groups[] = Yaml::parseFile($file)['group'] ?? null;
        }

        $files = [
            ...$this->listFiles(resource_path('definitions/os_detection/groups/*.yaml')),
            ...$this->listFiles(resource_path('definitions/os_discovery/groups/*.yaml')),
        ];
        $groupNames = array_map(fn (string $file): string => basename($file, '.yaml'), array_values($files));

        $this->assertSame([], array_values(array_diff($groupNames, $groups)), 'No OS belongs to these groups');
    }

    private function validateYamlFilesAgainstSchema(string $dir, string $schema_file): void
    {
        $errors = [];
        // reuse one validator so the schema is loaded and checked once, not per file
        $validator = new Validator;

        foreach ($this->listFiles($dir . '/*.yaml') as $file) {
            $error = $this->validateFileAgainstSchema($file, $schema_file, $validator);
            if ($error) {
                $errors[] = $error;
            }
        }

        $count = count($errors);
        $this->assertEmpty($errors, implode("\n", $errors) . "\nFiles with errors: $count\n\n");
    }

    private function listFiles(string $pattern): array
    {
        return collect(glob($pattern))
            ->reduce(function ($array, $file) {
                if (Str::contains($file, $this->excluded)) {
                    return $array;
                }

                $name = basename($file);
                $array[$name] = $file;

                return $array;
            }, []);
    }

    /**
     * @param  string  $schema_file  full path
     * @param  Validator  $validator  reuse a validator to avoid reloading the schema
     */
    private function validateFileAgainstSchema(string $filePath, string $schema_file, Validator $validator): ?string
    {
        $schema = (object) ['$ref' => 'file://' . $schema_file];
        $filename = basename($filePath);

        try {
            $data = str_ends_with($filePath, '.json')
            ? json_decode(file_get_contents($filePath))
            : Yaml::parse(file_get_contents($filePath));
        } catch (ParseException $parseException) {
            throw new ExpectationFailedException("$filePath Could not be parsed", null, $parseException);
        }

        try {
            $validator->validate(
                $data,
                $schema,
                Constraint::CHECK_MODE_TYPE_CAST | Constraint::CHECK_MODE_VALIDATE_SCHEMA | Constraint::CHECK_MODE_EXCEPTIONS
            );
        } catch (JsonDecodingException|ValidationException $parseException) {
            // Output the filename so we know what file failed
            $error = $parseException->getMessage();
            if (str_contains($error, 'Error validating /discovery/')) {
                $error = 'Discovery must contain an identifier sysObjectID or sysDescr';
            }

            return "$filename failed to validate against $schema_file\n\n$error";
        }

        if (! $validator->isValid()) {
            $errors = collect($validator->getErrors())
                ->reduce(fn ($out, $error): string => sprintf("%s[%s] %s\n", $out, $error['property'], $error['message']), '');

            return "$filename failed to validate against $schema_file\n\n$errors";
        }

        return null;
    }
}
