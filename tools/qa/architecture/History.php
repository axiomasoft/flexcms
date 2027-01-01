<?php

declare(strict_types=1);

namespace FlexQa\Architecture;

final class History
{
    /** @var array<string, int> */
    public array $touches = [];

    /** @var array<string, int> */
    public array $churn = [];

    /** @var array<string, int> */
    public array $cochange = [];

    /** @var list<string> */
    public array $commits = [];

    /** @param array<string, string> $owners */
    public function __construct(string $log, array $owners)
    {
        foreach (explode('@@', trim($log)) as $entry) {
            if ($entry === '') {
                continue;
            }
            $lines = explode("\n", trim($entry));
            $sha = array_shift($lines);
            if (preg_match('/^[0-9a-f]{40,64}$/D', $sha) !== 1) {
                throw new \InvalidArgumentException('Expected git log --format=@@%H --numstat');
            }
            $this->commits[] = $sha;
            $changed = [];
            foreach ($lines as $line) {
                $parts = explode("\t", $line, 3);
                if (isset($parts[2], $owners[$parts[2]])) {
                    [$added, $removed, $file] = $parts;
                    $this->touches[$file] = ($this->touches[$file] ?? 0) + 1;
                    $this->churn[$file] = ($this->churn[$file] ?? 0) + (int) $added + (int) $removed;
                    $changed[$owners[$file]] = true;
                }
            }

            $packages = array_keys($changed);
            sort($packages);
            foreach ($packages as $i => $one) {
                foreach (array_slice($packages, $i + 1) as $two) {
                    $pair = $one.' + '.$two;
                    $this->cochange[$pair] = ($this->cochange[$pair] ?? 0) + 1;
                }
            }
        }
        arsort($this->cochange);
    }
}
