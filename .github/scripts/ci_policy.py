"""Deterministic compatibility matrix and aggregate gate."""
import json
import os
import sys

OS = ('ubuntu-latest', 'windows-latest')
PHP = ('7.4', '8.1', '8.2', '8.3', '8.4', '8.5', '8.6')
GROUPS = ('plan', 'test', 'style', 'core-consumers', 'full-consumers', 'full-experimental', 'laravel-resolution')

def matrix(versions):
    return [{'os': os_name, 'php': php} for os_name in OS for php in versions]

def plan(event, ref, reduced):
    full = event in ('pull_request', 'workflow_dispatch') or not reduced
    if event not in ('pull_request', 'workflow_dispatch', 'push'):
        raise ValueError('Unsupported event')
    if event == 'push' and ref != 'refs/heads/main' and not ref.startswith('refs/tags/v'):
        raise ValueError('Unsupported ref')
    tag = event == 'push' and ref.startswith('refs/tags/v')
    return {
        'test': matrix(PHP if full else (() if tag else ('7.4', '8.5'))),
        'core': matrix(PHP if full else ('8.5',)),
        'full': matrix(PHP[:-1] if full else ('8.5',)),
        'experimental': matrix(('8.6',) if full else ()),
        'style': full or not tag,
        'laravel': full,
        'full_run': full,
        'tag': tag,
    }

def compatible(results):
    return set(results) == set(GROUPS) and all(
        results[name] == 'success' or (name == 'full-experimental' and results[name] == 'failure')
        for name in GROUPS
    )

def main():
    if sys.argv[1:] == ['plan']:
        result = plan(os.environ['GITHUB_EVENT_NAME'], os.environ['GITHUB_REF'], os.environ.get('REDUCED_CI') == 'true')
        with open(os.environ['GITHUB_OUTPUT'], 'a', encoding='utf-8') as output:
            for name, value in result.items():
                print(f'{name}={json.dumps(value, separators=(",", ":"))}', file=output)
    elif sys.argv[1:] == ['gate']:
        needs = json.loads(os.environ['CI_NEEDS'])
        if not compatible({name: value['result'] for name, value in needs.items()}):
            print('Compatibility gate failed: mandatory group missing, unsuccessful or skipped.', file=sys.stderr)
            return 1
        print('All mandatory compatibility groups succeeded.')
    else:
        return 1
    return 0

if __name__ == '__main__':
    sys.exit(main())
