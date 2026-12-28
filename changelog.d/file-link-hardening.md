- **Security:** on iOS, importing a picked file refuses a symbolic link (one
  into the app's container would have imported the app's own files), a
  directory or any other item that is not a regular file, and the document
  picker hands over copies (`asCopy`) that are deleted once imported
  (board #118).

- **Security:** on Android, `importUri` and every picker import refuse a URI
  of the app's own content providers (its FileProvider or any authority of
  the app), besides any scheme other than `content` (board #118).

- **Security:** on Android, a deep link reaches PHP only when one of the
  app's declared links matches it; an explicit intent with any other `data`
  is ignored, as on iOS. `docs/navigation.md` says what a declared link may
  still carry (board #118).
