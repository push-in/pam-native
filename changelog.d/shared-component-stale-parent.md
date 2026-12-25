- A component instance used in more than one place, by its owner's
  `render()` and by a component the owner renders
  (`Column::make(View::make($this->clock), $this->inner)` with `$inner`
  also placing `$this->clock`), or moved to another parent while memoized,
  no longer leaves a stale copy on screen when its state changes. Its
  changes only reached the parent it last rendered under, so the other
  parent kept its memoized render with the old element. A full render of
  1,000 memoized children costs 0.5% more instructions (callgrind)
  (board #1208).
