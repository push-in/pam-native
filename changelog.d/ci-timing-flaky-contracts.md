- Tests: two CI contracts no longer depend on the simulator's or emulator's
  speed. The iOS modal test waits for the modal to present and then for
  editing to end (5 s ceiling) instead of 0.05 s and 0.6 s, and checks that
  the field was editing first. The Android settling-tap pager test treats a
  pager that came to rest before the tap as inconclusive and tries again (3
  attempts); a valid attempt still fails on zero or repeated momentum ends.
