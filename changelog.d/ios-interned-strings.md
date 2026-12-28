- iOS: OPcache reserves 8 MiB for interned strings, PHP's default, instead
  of 16, as Android does since board #1173. The buffer's hash table, a
  quarter of it, is written at start-up and stays in the app's memory
  footprint, so an idle application keeps 2 MiB less (board #1237). The
  showcase interns about 600 KiB of strings; an application that fills the
  buffer keeps working, with the extra strings stored per script.
