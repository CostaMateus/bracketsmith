import re
import unittest
from pathlib import Path
from ci_policy import plan, compatible

class PolicyTest(unittest.TestCase):
    def test_pr_and_dispatch_always_full(self):
        for event in ('pull_request', 'workflow_dispatch'):
            p = plan(event, 'refs/heads/main', True)
            self.assertEqual((14,14,12,2,True,True), (len(p['test']),len(p['core']),len(p['full']),len(p['experimental']),p['style'],p['laravel']))
            self.assertTrue(p['full_run'])

    def test_rollout_is_fail_closed(self):
        for ref in ('refs/heads/main', 'refs/tags/v0.9.2'):
            self.assertTrue(plan('push',ref,False)['full_run'])

    def test_reduced_main_and_tag(self):
        p = plan('push','refs/heads/main',True)
        self.assertEqual((4,2,2,0,True,False), (len(p['test']),len(p['core']),len(p['full']),len(p['experimental']),p['style'],p['laravel']))
        p = plan('push','refs/tags/v0.9.2',True)
        self.assertEqual((0,2,2,0,False,False), (len(p['test']),len(p['core']),len(p['full']),len(p['experimental']),p['style'],p['laravel']))

    def test_workflow_uses_trusted_policy_and_fixed_hosted_labels(self):
        workflow = (Path(__file__).resolve().parents[1] / 'workflows' / 'compatibility.yml').read_text(encoding='utf-8')
        jobs = dict(re.findall(r'^  ([a-z][a-z-]*):\n(.*?)(?=^  [a-z][a-z-]*:\n|\Z)', workflow.split('jobs:\n', 1)[1], re.M | re.S))
        for name in ('plan', 'compatibility-gate'):
            self.assertIn("ref: ${{ github.event.pull_request.base.sha || github.sha }}", jobs[name])
            self.assertIn('persist-credentials: false', jobs[name])
        self.assertIn('test_ci_policy.py', jobs['test'])
        for name in ('test', 'core-consumers', 'full-consumers', 'full-experimental'):
            self.assertRegex(jobs[name], r"(?m)^    runs-on: \$\{\{ matrix\.os == 'windows-latest' && 'windows-latest' \|\| 'ubuntu-latest' \}\}$")
        for name in ('plan', 'style', 'laravel-resolution', 'compatibility-gate', 'tag-identity'):
            self.assertRegex(jobs[name], r'(?m)^    runs-on: ubuntu-latest$')

    def test_gate_fails_closed(self):
        valid = dict.fromkeys(('plan','test','style','core-consumers','full-consumers','full-experimental','laravel-resolution'),'success')
        self.assertTrue(compatible(valid))
        for name in valid:
            for failure in ('failure','skipped','cancelled',''):
                self.assertEqual(name == 'full-experimental' and failure == 'failure', compatible(dict(valid, **{name: failure})))
        self.assertFalse(compatible({}))

if __name__ == '__main__':
    unittest.main()
