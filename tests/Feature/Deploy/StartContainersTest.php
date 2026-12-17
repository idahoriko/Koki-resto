<?php

use Illuminate\Support\Facades\File;
use Symfony\Component\Process\Process;

// deploy/app-staging/mulai-wadah.sh, run on the server by deploy.sh, against a fake docker. On 18 Dec 2026 Docker
// failed to recreate one container during `up` on staging and production; production lost its web container, which
// came back under a temporary name after `up` ran again.

/** A fake docker: containers in a file ("service name state health"), each `up` counted. */
const FAKE_DOCKER = <<<'BASH'
#!/usr/bin/env bash
S="$FAKE_DOCKER_DIR"
C="$S/containers"
touch "$C"
echo "$*" >> "$S/calls"
add() { grep -q "^$1 " "$C" || echo "$1 $2 running $3" >> "$C"; }
case "$*" in
    "compose build --pull") echo built ;;
    "compose config --services") printf '%s\n' koki-app-db koki-app koki-app-queue koki-app-scheduler ;;
    "compose up -d --remove-orphans")
        n=$(( $(cat "$S/ups" 2>/dev/null || echo 0) + 1 )); echo "$n" > "$S/ups"
        add koki-app-db koki-app-db healthy
        add koki-app-queue koki-app-queue healthy
        add koki-app-scheduler koki-app-scheduler healthy
        sc="$(cat "$S/scenario")"
        if [ "$sc" = broken ] || { [ "$sc" = flaky ] && [ "$n" -eq 1 ]; }; then
            echo "Error response from daemon: removal of container 3b3dbf8c80c0 is already in progress" >&2
            exit 1
        fi
        if [ "$sc" = flaky ]; then add koki-app 3b3dbf8c80c0_koki-app starting; else add koki-app koki-app starting; fi ;;
    "compose ps --services --status running") awk '$3 == "running" { print $1 }' "$C" ;;
    "compose ps -a --format {{.Name}}") awk '{ print $2 }' "$C" ;;
    "compose ps -a --format {{.Service}} {{.State}} {{.Health}}")
        awk '{ print $1, $3, $4 }' "$C"
        sed -i.bak 's/ starting$/ healthy/' "$C" ;;
    "compose ps" | "compose ps -a") cat "$C" ;;
    inspect\ *) awk -v n="$2" '$2 == n { f = 1 } END { exit !f }' "$C" ;;
    rename\ *) awk -v a="$2" -v b="$3" '$2 == a { $2 = b } { print }' "$C" > "$C.new" && mv "$C.new" "$C" ;;
    *) echo "fake docker: $*" >&2; exit 2 ;;
esac
BASH;

function startContainers(string $scenario, array $env = []): array
{
    $dir = sys_get_temp_dir().'/koki-wadah-'.bin2hex(random_bytes(4));
    File::ensureDirectoryExists("$dir/bin");
    File::put("$dir/bin/docker", FAKE_DOCKER);
    chmod("$dir/bin/docker", 0755);
    File::put("$dir/scenario", $scenario);

    $process = new Process(['bash', base_path('deploy/app-staging/mulai-wadah.sh')], $dir, [
        'PATH' => "$dir/bin:".getenv('PATH'),
        'FAKE_DOCKER_DIR' => $dir,
        'KOKI_PAUSE_SECONDS' => '0',
        ...$env,
    ]);
    $process->run();
    $result = [
        'exit' => $process->getExitCode(),
        'out' => $process->getOutput(),
        'err' => $process->getErrorOutput(),
        'ups' => (int) trim((string) @file_get_contents("$dir/ups")),
        'containers' => trim((string) @file_get_contents("$dir/containers")),
    ];
    File::deleteDirectory($dir);

    return $result;
}

it('builds, starts every container once and waits until they are healthy', function () {
    $r = startContainers('ok');

    expect($r['exit'])->toBe(0)
        ->and($r['ups'])->toBe(1)
        ->and($r['err'])->toBe('')
        ->and($r['out'])->toContain('built')
        ->and($r['out'])->not->toContain('Nama wadah dipulihkan')
        ->and($r['containers'])->toContain('koki-app koki-app running healthy');
});

it('starts the container Docker failed to recreate, gives back its name, and waits until it is healthy', function () {
    $r = startContainers('flaky');

    expect($r['exit'])->toBe(0)
        ->and($r['ups'])->toBe(2)
        ->and($r['err'])->toContain('docker compose up gagal (percobaan 1 dari 5)')
        ->and($r['err'])->toContain('Belum jalan: koki-app')
        ->and($r['out'])->toContain('Nama wadah dipulihkan: 3b3dbf8c80c0_koki-app -> koki-app')
        ->and($r['containers'])->toContain('koki-app koki-app running healthy')
        ->and($r['containers'])->not->toContain('3b3dbf8c80c0_');
});

it('fails the deploy when a container never runs', function () {
    $r = startContainers('broken', ['KOKI_UP_TRIES' => '3', 'KOKI_HEALTH_SECONDS' => '0']);

    expect($r['exit'])->toBe(1)
        ->and($r['ups'])->toBe(3)
        ->and($r['err'])->toContain('GAGAL: tidak jalan: koki-app');
});
