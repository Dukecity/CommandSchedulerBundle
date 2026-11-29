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

The file "SchedulerCommandSubscriber.php" is an example how you can subscribe to them.
It will add an additional logging at the moment.
Just copy the file to your /src/EventSubscriber/ Folder and adjust it to your needs.
