- Benchmarks: `benchmarks/mobile/frames.py --pam <runs> --native <runs>`
  pools several runs of the platform-native baseline and gives, for every
  frame scenario, the PAM Native ÷ native ratio of the CPU frame time
  P50/P90/P99 and the overrun P99 per run, their geometric mean and a 95%
  interval, read against the ±5% frame goal; the new state per frame of the
  streams too. One run did not settle that goal: the same commit gave 1.01×
  to 1.29× for the `phpStateStream` P99 (board #1315).
