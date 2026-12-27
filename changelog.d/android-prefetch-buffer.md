- Android: the OPcache prefetch at process start reads through 8 KiB buffers
  instead of 128 KiB ones. The four 128 KiB buffers went to ART's large object
  space, which an idle app never gives back, and kept 512 KiB of garbage
  resident after every launch (board #1362).
