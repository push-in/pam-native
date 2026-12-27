- **Security:** on iOS, OTA slots move from
  `Documents/pam/{updates,ota-releases}`, which iCloud and Finder back up,
  to `Library/Application Support/pam/`, excluded from backups. The host
  hashed `active.bundle` against `active.json` only, and both sat in the
  same directory, so an edited backup restore could plant PHP that ran inside
  the app with its keychain and session. Now the host reads slots only from
  the new directories and deletes what is left in `Documents` on the first
  launch, without reading it: the update is downloaded again. The host passes
  the path to PHP as `PAM_NATIVE_UPDATES_DIR`, and
  `UpdateSlotManager::forRuntime()` prefers it. The record of the newest
  activated OTA sequence (`updates.sequence`) moves along with the slots, so
  the anti-replay check keeps refusing older manifests after the move.
  Android is unchanged (`allowBackup=false`) (board #881).
