- Benchmarks: the Android baseline fails at 4 vCPUs when a PHP state stream
  shows a new state on fewer frames than 0.98× the native app's, like it
  already did for idle memory. The commit deferral of board #1290 (0.975×)
  had reached `main` without failing a job (board #1313).
