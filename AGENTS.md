# d3yii2/d3pop3: module facts

## Pitfalls
- Deadlock 1213 on `INSERT INTO d3pop3_email_address` (IREKINI-4H): overlapping `d3pop3/read` runs saved
  the same message. `actionRead` now takes a `flock` on `@runtime/d3pop3-read.lock`.
- `yii\symfonymailer\Mailer` catches send exceptions, logs them as errors and returns false (IREKINI-4E). `D3Mail::send()`
  wraps the transport in `RecordingTransport` to see the reason; a 550/551/553 sets `isRecipientRejected()`.
