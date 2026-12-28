- iOS: lists of strings show their rows. `NativeList::make()`,
  `FlatList::make()` with strings, `SectionList::make()` and the legacy
  `VirtualizedList::make()` came out empty on iOS (the rows, `rowHeight` and
  the section headers were decoded and never drawn), so the list did not
  scroll. They now draw like on Android: one row per item at `rowHeight`
  (48 pt by default), 16 pt text, bold section headers that read as headers,
  the list's `textColor`, `initialScrollIndex`, `inverted` and the
  horizontal axis, with recycled labels for the rows on screen and the
  prefetch window only. A `rowHeight` is at most 2,000 pt there, so a huge
  or infinite one no longer stops the app, and a list filtered while
  scrolled past its new end lands on that end instead of showing nothing
  (board #990).
