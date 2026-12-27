- Android: small batches of a PHP state stream that pile up during one long
  frame are committed in the next frame again. The heavy-commit rule (32 or
  more mutations leave the frame) counted every update of every pending
  batch, so 7 ticks that change the same few properties passed it, and the
  frame after them drew without the new state: 50 of the 58 stream frames
  without a new state on the CI emulator with 4 vCPUs. An update now counts
  once per node and property, and a layout once per node, across the pending
  batches (board #1290).
