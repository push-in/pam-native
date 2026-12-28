- **Security:** releases attest their assets in a job of its own. The iOS,
  Android and PHP SDK packaging jobs, which run xcodebuild, Gradle and its
  Maven dependencies, no longer get an OIDC token: they report the SHA-256 of
  each file they built, and the new `attest` job, which checks nothing out,
  downloads the artifacts by ID, refuses any digest mismatch (the
  accessibility evidence included) and attests only the files it checked. A
  compromised build dependency can no longer request a provenance attestation
  of `push-in/pam-native` for a file of its choosing. The SBOM is generated in
  the PHP SDK job and attested by `attest` (board #217).
