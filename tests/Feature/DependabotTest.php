<?php

use MathiasGrimm\GlimpseCli\Commands\InitCommand;
use Symfony\Component\Yaml\Yaml;

/**
 * The actions of a workflow with their commit and version comment, by name.
 *
 * @return array<string, string>
 */
function actionPins(string $yaml): array
{
    preg_match_all('/^[ -]*uses: ([^@\s]+)@(.+)$/m', $yaml, $matches);

    return array_combine($matches[1], $matches[2]);
}

test('Dependabot updates only the actions, weekly, in one PR and after a cooldown', function () {
    $config = Yaml::parseFile(base_path('.github/dependabot.yml'));

    expect($config['version'])->toBe(2)
        // One entry: no Composer updates.
        ->and($config['updates'])->toHaveCount(1);

    $update = $config['updates'][0];

    expect($update['package-ecosystem'])->toBe('github-actions')
        ->and($update['directory'])->toBe('/')
        ->and($update['schedule']['interval'])->toBe('weekly')
        ->and($update['cooldown'])->toBe(['default-days' => 7])
        ->and(array_values($update['groups']))->toBe([['patterns' => ['*']]])
        // Our own workflows stay at the major tag.
        ->and($update['ignore'])->toBe([['dependency-name' => 'mathiasgrimm/glimpse-cli*']]);
});

test('the check-only template uses the same actions as ci.yml', function () {
    $template = actionPins(InitCommand::WORKFLOW_TEMPLATE);
    $ci = actionPins((string) file_get_contents(base_path('.github/workflows/ci.yml')));

    expect($template)->toHaveKeys(['actions/checkout', 'shivammathur/setup-php']);

    foreach ($template as $action => $pin) {
        expect($pin)->toBe($ci[$action] ?? null, "Dependabot does not update the template. In WORKFLOW_TEMPLATE in app/Commands/InitCommand.php, set {$action} to the commit and version comment it has in .github/workflows/ci.yml.");
    }
});
