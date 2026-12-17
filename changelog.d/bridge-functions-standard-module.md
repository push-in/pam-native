- Fix (Android, iOS): an app crashed on launch (SIGSEGV on the PHP worker)
  when code in the global namespace checked for a bridge function with a
  literal name, such as `function_exists('pam_native_commit')` or
  `is_callable('pam_native_error')`. OPcache's optimizer folds those calls
  and reads the module of the function it finds; the bridges registered
  their functions without one. They are now registered under the standard
  module, the way PHP registers a SAPI's functions and the PAM runtime
  registers its own (board #850).
