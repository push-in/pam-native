- Performance: `VirtualizedList::of` keeps its keys across renders. The
  items of the list's previous render (an unchanged array, one with items
  added or removed at its start or end, or with a few edited) keep their
  keys, and only new or edited items get their key computed, instead of
  every item on every render. On a 10,000-message chat (host, one core,
  median of 3 rounds), the PHP time of `of()` for a new message fell from
  2.25 ms to 0.40 ms, for an edited message from 2.16 ms to 0.43 ms, and
  for an unchanged list from 2.03 ms to 0.013 ms; a list replaced on every
  render also got faster (1.95 to 1.35 ms), with the same keys. It applies
  to the default key and to a `static` `$key` taking the item only; an
  object item mutated in place keeps its key, like its row (board #1142).
