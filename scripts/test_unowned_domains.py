"""No tracked file outside the changelogs names a domain the project does not own.

Whoever registers such a domain serves the schemas an editor fetches through
$schema and $id, the links users copy from examples and tests, and the
identity GitHub gives commits made with its addresses (push-in/pam-team#396).
The match ignores case, like DNS, and covers subdomains.
"""

import subprocess
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
UNOWNED_DOMAINS = (r"pam\.dev",)


class UnownedDomainsTest(unittest.TestCase):
    def test_the_repository_names_no_domain_the_project_does_not_own(self) -> None:
        for domain in UNOWNED_DOMAINS:
            result = subprocess.run(
                [
                    "git", "-C", str(ROOT), "grep", "-n", "-i", "-I", "-E",
                    rf"(^|[^a-z0-9-]){domain}($|[^a-z0-9-])",
                    "--", ".", ":!CHANGELOG.md", ":!**/CHANGELOG.md",
                ],
                capture_output=True,
                text=True,
                check=False,
            )
            # git grep: 0 found, 1 none, anything else is an error.
            self.assertIn(result.returncode, (0, 1), result.stderr)
            self.assertEqual("", result.stdout, "tracked files name a domain the project does not own")


if __name__ == "__main__":
    unittest.main()
