- Benchmarks: `phpStateStream` starts with the list six swipes away from its
  top, and the swipes stop with the stream. From the top, the alternating
  swipes flung the list back into its edge, and the overscroll stretch frames
  (100-260 ms on the emulator, in both apps) were the scenario's P99. The
  swipes also kept going for up to 900 ms after the stream, and in
  `phpStateStreamBare` the list came back at its top under them (board
  #1307).
