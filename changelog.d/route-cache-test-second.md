- Tests: the route check cache test (`arch_v2_route_compiler.php`) and the
  route stamp test in `tests/cli/unit.php` give the edited file an mtime two
  seconds ahead instead of counting on the write and the check landing in the
  same second. When the clock turned between the two, the file was older than
  the check, was cached as it should be, and the test failed.
