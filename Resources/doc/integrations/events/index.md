# Events

There are 5 events. This feature is still in development and may change over time.

| Event                                | Info                                                          |
| ------------------------------------ | ------------------------------------------------------------- |
| `SchedulerCommandCreatedEvent`       | After an command was created                                  |
| `SchedulerCommandFailedEvent`        | Commands Failed from MonitorCall                              |
| `SchedulerCommandMonitorOkEvent`     | MonitorCall found no failed commands (only with `send_ok`)    |
| `SchedulerCommandPreExecutionEvent`  | Before Execution of an command                                |
| `SchedulerCommandPostExecutionEvent` | After Execution of an command                                 |


## EventSubscriber

You can subscribe to Events which are fired from the Bundle.

The file "CustomSchedulerCommandSubscriber.php" is an example how you can subscribe to them.
Just copy the file to your /src/EventSubscriber/ Folder and adjust it to your needs.

The bundle registers these subscribers of its own:

| Subscriber                      | Does                                                                     |
| ------------------------------- | ------------------------------------------------------------------------ |
| `SchedulerCommandSubscriber`    | Logs created commands and executions                                     |
| `AuditLogListener` (Doctrine)   | Logs who changed a scheduled command (channel `command_scheduler_audit`, see the README) |
| `PingBackSubscriber`            | POSTs to the ping back (failed) URL after an execution (10 s timeout), or dispatches a `PingBackMessage` with `ping_back_async` |
| `FailureNotificationSubscriber` | Notifies right after a failed run (option `failure_notification`)        |
| `MonitorNotificationSubscriber` | Sends the `scheduler:monitor` result to the `monitor_mail` recipients    |

`SchedulerCommandPostExecutionEvent::getExecutionResult()` tells why a command succeeded, failed or did not run.
