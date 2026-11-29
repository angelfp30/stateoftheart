<?php

use App\Services\Operations\SystemdWorkerBoundary as Boundary;

test('initialization property parser preserves an explicit empty value', function () {
    $properties = Boundary::parseProperties("CapabilityBoundingSet=\nAmbientCapabilities=\nNoNewPrivileges=yes\n");
    expect(array_key_exists('CapabilityBoundingSet', $properties))->toBeTrue();
    expect($properties['CapabilityBoundingSet'])->toBe('');
    Boundary::assertProperties($properties, ['CapabilityBoundingSet' => '', 'AmbientCapabilities' => '', 'NoNewPrivileges' => 'yes']);
});

test('initialization rejects absent or unexpected properties without granting capabilities', function (string $output) {
    expect(fn () => Boundary::assertProperties(Boundary::parseProperties($output),
        ['CapabilityBoundingSet' => '', 'AmbientCapabilities' => '']))->toThrow(RuntimeException::class);
})->with(['', "AmbientCapabilities=\n", "CapabilityBoundingSet=cap_chown\nAmbientCapabilities=\n",
    "CapabilityBoundingSet=\nAmbientCapabilities=cap_net_bind_service\n"]);

test('initialization property parser rejects malformed or duplicate output', function (string $output) {
    expect(fn () => Boundary::parseProperties($output))->toThrow(RuntimeException::class, 'worker_boundary_property_format');
})->with(['not a property', "CapabilityBoundingSet=\nCapabilityBoundingSet=cap_chown\n"]);

test('initialization validates actual zero process capability masks and no new privileges', function () {
    $status = "CapInh:\t0000000000000000\nCapBnd:\t0000000000000000\nCapEff:\t0000000000000000\nCapPrm:\t0000000000000000\nCapAmb:\t0000000000000000\nNoNewPrivs:\t1\n";
    expect(Boundary::processSecurity($status))->toHaveCount(6);
    foreach (['CapInh', 'CapBnd', 'CapEff', 'CapPrm', 'CapAmb', 'NoNewPrivs'] as $key) {
        $unexpected = preg_replace('/^'.$key.':.*$/m', $key.': '.($key === 'NoNewPrivs' ? '0' : '0000000000000001'), $status);
        expect(fn () => Boundary::processSecurity($unexpected))->toThrow(RuntimeException::class, 'worker_boundary_process_security:'.$key);
        $missing = preg_replace('/^'.$key.':.*\n/m', '', $status);
        expect(fn () => Boundary::processSecurity($missing))->toThrow(RuntimeException::class, 'worker_boundary_process_security:'.$key);
    }
});
