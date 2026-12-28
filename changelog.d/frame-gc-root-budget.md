- Performance (epic #702): the cycle collection the runtime runs between
  frames adapts its root budget, as PHP's own collector does. With a fixed
  budget of 40,000 roots, a component holding 40,000 or more arrays (a chat
  with 50,000 messages in a `VirtualizedList::of`) ran a full collection
  after every change and freed nothing: each change copies the list, and
  releasing the old copy puts every item back in the root buffer. A
  collection that frees fewer than 100 values now moves the budget to its
  roots plus the base budget; a productive one lowers it a step, back to the
  base. Host build, one new message per tick: 221 collections in 220 ticks
  (~5 ms per tick at 50,000 messages, ~10 ms at 100,000) to 1. Cyclic garbage
  is still collected after the base budget of new roots
  (`frame_cycle_collection.php`). `PAM_NATIVE_FRAME_GC` is unchanged (board
  #1165).
