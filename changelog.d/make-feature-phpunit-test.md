- Fixed: `pam native make:feature` writes its service test
  (`tests/Features/<Name>ServiceTest.php`) as a PHPUnit `TestCase`. It was a
  loose script, which PHPUnit reported as a missing class, so `pam test` in a
  new `native` app exited with 1 right after the first generated feature.
