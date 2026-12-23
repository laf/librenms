<?php

declare(strict_types=1);

namespace LibreNMS\Tests\Unit\Util;

use LibreNMS\Tests\TestCase;
use LibreNMS\Util\OsDefinition;

final class OsDefinitionTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();

        $this->directory = sys_get_temp_dir() . '/librenms-os-definition-' . uniqid();
        mkdir("$this->directory/groups", recursive: true);
    }

    protected function tearDown(): void
    {
        array_map(unlink(...), [...glob("$this->directory/*.yaml"), ...glob("$this->directory/groups/*.yaml")]);
        rmdir("$this->directory/groups");
        rmdir($this->directory);

        parent::tearDown();
    }

    public function testDetectionInheritsGroupSettingsWithOsTakingPrecedence(): void
    {
        $this->write('groups/acme', <<<'YAML'
            icon: acme
            mib_dir: acme
            over:
                - { graph: device_bits, text: Traffic }
                - { graph: device_processor, text: CPU }
            YAML);
        $this->write('acme-switch', <<<'YAML'
            os: acme-switch
            group: acme
            icon: acme-switch
            over:
                - { graph: device_mempool, text: Memory }
                - { graph: device_bits, text: Traffic }
            YAML);
        $this->write('other', "os: other\n");

        $definitions = OsDefinition::loadAllDetection($this->directory);

        $this->assertSame(['acme-switch', 'other'], array_keys($definitions));
        $this->assertSame('acme-switch', $definitions['acme-switch']['icon']);
        $this->assertSame('acme', $definitions['acme-switch']['mib_dir']);
        $this->assertSame(['device_mempool', 'device_bits', 'device_processor'], array_column($definitions['acme-switch']['over'], 'graph'));
        $this->assertSame(['os' => 'other'], $definitions['other']);
    }

    public function testDiscoveryMergesOsOverGroup(): void
    {
        $this->write('groups/acme', <<<'YAML'
            modules:
                os:
                    hardware: GROUP-MIB::hardware.0
                    version: GROUP-MIB::version.0
                sensors:
                    state:
                        data:
                            - { num_oid: '.1.4.{{ $index }}', index: 'psu.{{ $index }}', state_name: psuStatus, descr: Group PSU }
                            - { num_oid: '.1.4.{{ $index }}', index: 'alarm.{{ $index }}', state_name: psuStatus, descr: Group alarm }
                            - { num_oid: '.1.4.{{ $index }}', index: 'psu.{{ $index }}', state_name: psuHealth, descr: Group health }
            YAML);
        $this->write('acme-switch', <<<'YAML'
            modules:
                os:
                    version: OS-MIB::version.0
                sensors:
                    state:
                        data:
                            - { num_oid: '.1.5.{{ $index }}', state_name: fanStatus, descr: OS fan }
                            - { num_oid: '.1.4.{{ $index }}', index: 'psu.{{ $index }}', state_name: psuStatus, descr: OS PSU }
            YAML);

        $modules = OsDefinition::loadDiscovery($this->directory, 'acme-switch', 'acme')['modules'];

        $this->assertSame(['hardware' => 'GROUP-MIB::hardware.0', 'version' => 'OS-MIB::version.0'], $modules['os']);
        // only the entry for the same sensor is replaced
        $this->assertSame(['OS fan', 'OS PSU', 'Group alarm', 'Group health'], array_column($modules['sensors']['state']['data'], 'descr'));
    }

    public function testDiscoveryLoadsWhenOnlyOneDefinitionExists(): void
    {
        $this->write('groups/acme', "modules:\n    os:\n        version: GROUP-MIB::version.0\n");
        $this->write('standalone', "modules:\n    os:\n        version: OS-MIB::version.0\n");

        $this->assertSame('GROUP-MIB::version.0', OsDefinition::loadDiscovery($this->directory, 'no-file', 'acme')['modules']['os']['version']);
        $this->assertSame('OS-MIB::version.0', OsDefinition::loadDiscovery($this->directory, 'standalone', 'no-file')['modules']['os']['version']);
        $this->assertSame('OS-MIB::version.0', OsDefinition::loadDiscovery($this->directory, 'standalone', null)['modules']['os']['version']);
        $this->assertSame([], OsDefinition::loadDiscovery($this->directory, 'no-file', null));
    }

    private function write(string $name, string $yaml): void
    {
        file_put_contents("$this->directory/$name.yaml", $yaml);
    }
}
