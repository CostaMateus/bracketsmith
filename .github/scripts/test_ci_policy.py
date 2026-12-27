import unittest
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

    def test_gate_fails_closed(self):
        valid = dict.fromkeys(('plan','test','style','core-consumers','full-consumers','full-experimental','laravel-resolution'),'success')
        self.assertTrue(compatible(valid))
        for name in valid:
            for failure in ('failure','skipped','cancelled',''):
                self.assertEqual(name == 'full-experimental' and failure == 'failure', compatible(dict(valid, **{name: failure})))
        self.assertFalse(compatible({}))

if __name__ == '__main__':
    unittest.main()
