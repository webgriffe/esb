Upgrade guide
=============

Upgrade from 2.x to 3.0
-----------------------

### Requirements

* PHP 8.1, 8.2, 8.3, 8.4 or 8.5.
* Beanstalkd and Elasticsearch 7.* as before.

### Dependencies

Several dependencies moved to a new major version. If your ESB application requires any of these packages directly, or uses their APIs, make sure your code and your own constraints are compatible:

| Package                                   | 2.x       | 3.0                |
|-------------------------------------------|-----------|--------------------|
| `symfony/dependency-injection`            | ^4.3      | ^6.4               |
| `symfony/config`                          | ^4.3      | ^6.4               |
| `symfony/serializer`                      | ^4.3      | ^6.4               |
| `symfony/property-access`                 | ^4.3      | ^6.4               |
| `symfony/property-info`                   | ^4.3      | ^6.4               |
| `symfony/yaml`                            | ^4.3      | ^5.4               |
| `symfony/deprecation-contracts`           | ^2.1      | ^3.0               |
| `monolog/monolog`                         | ^1.23     | ^3.0               |
| `psr/log`                                 | ^1.1      | ^2.0 \|\| ^3.0     |
| `ramsey/uuid`                             | ^3.8      | ^4.7               |
| `dragonmantank/cron-expression`           | ^2.0      | ^3.3               |
| `pagerfanta/pagerfanta`                   | ^2.4      | ^4.0               |
| `doctrine/annotations`                    | ^1.8      | removed            |

The framework still runs on [Amp](https://amphp.org/) version 2: producers and workers keep returning Amp v2 iterators and promises, and any Amp library you use must be compatible with Amp v2.

### Configuration (`esb.yml`)

* The `release_delay` worker option, deprecated in 2.x, has been removed. Use `error_retry_delay` instead:

  ```yaml
  flows:
    my_flow:
      worker:
        error_retry_delay: 10   # was: release_delay: 10
  ```

* Services you fetch directly from the container (for example with `$kernel->getContainer()->get(...)`) must be declared `public: true`. Symfony 6 no longer lets you fetch private services from the compiled container.

* The `annotation_reader` service has been removed, and `serializer.class_metadata_factory.annotation_loader` has been replaced by `serializer.class_metadata_factory.attribute_loader`. Update any reference to them in your configuration.

* Symfony YAML and Dependency Injection features that were deprecated in Symfony 4.x and 5.x have been removed. If your configuration triggered deprecation notices with ESB 2.x, fix them before upgrading.

### Behavior changes

* All the worker instances of a flow are now started. In 2.x only the first instance actually ran, regardless of the `instances` worker option. If a flow sets `instances` greater than 1, its jobs are now worked concurrently by that many instances: make sure that the worker can safely run in parallel (shared files or resources, rate-limited APIs, processing order), or set `instances` to 1.
* Each production run (a repeat interval, a cron tick or an HTTP request) now has its own batch of jobs. If the producer fails, the jobs it produced before the error are still queued at the end of that run. In 2.x they stayed in a batch shared by the whole flow and were only queued by a later run.
* New jobs are stored in Elasticsearch with the bulk `create` action instead of `index`. A job whose UUID already exists in the index, for example because two production runs produced the same UUID at the same time, no longer overwrites the existing one: it is logged as not indexed and it is not queued.
* If Elasticsearch is unavailable (connection error, timeout or 5xx response) when a worker fetches its next job, the job goes back to the queue and the ESB process stops with an error. In 2.x the job was buried and the ESB kept running. Make sure that a process manager (for example systemd or Supervisor) restarts the ESB when it stops. Jobs that cannot be fetched for other reasons are still buried.

### Logging

* Custom Monolog handlers, formatters and processors registered in your configuration must be compatible with Monolog 3: log records are `Monolog\LogRecord` objects instead of arrays, and levels are `Monolog\Level` enum cases.
* The `setMaxDepth()` method of the Monolog normalizer formatters (for example `JsonFormatter` and `LineFormatter`) is now `setMaxNormalizeDepth()`. Update any `calls` to it in your `esb.yml`.
* Prefer level names (for example `'debug'` or `'warning'`) over the `Monolog\Logger::*` constants when you pass a level to a handler: the constants still work but are deprecated in Monolog 3.
* Your own PSR-3 logger implementations, if any, must implement the `psr/log` 2 or 3 interface, which has typed method signatures.

### API changes

These changes only affect you if your code implements, extends or calls the framework classes listed below.

* The queue management has been split into a queue backend and a batch manager:
  * `Webgriffe\Esb\Service\QueueManager` and `Webgriffe\Esb\Service\ProducerQueueManagerInterface` have been removed. Their job is now done by internal classes.
  * `Webgriffe\Esb\Service\WorkerQueueManagerInterface` has been replaced by `Webgriffe\Esb\Service\QueueBackendInterface`, which adds the `jobExists()` and `enqueueJobs()` methods.
* `ProducerInstanceInterface::produceAndQueueJobs()` now returns a promise that resolves to the number of queued jobs instead of `null`.
* `ProducerInterface::produce()` and `ProducerInstanceInterface::produceAndQueueJobs()` declare the `$data` parameter as `mixed`. Existing implementations without a parameter type keep working.
* `DateTimeBuilderInterface::build()` declares the `$time` parameter as `string`.
* The parameter of `JobInterface::addEvent()` has been renamed from `$tag` to `$event`. This only matters if you call it with named arguments.
* `Webgriffe\Esb\Model\FlowConfig::getWorkerReleaseDelay()` has been renamed to `getWorkerErrorRetryDelay()`.
* The web console pager now implements the Pagerfanta 4 interfaces:
  * The exception classes in the `Webgriffe\Esb\Console\Pager` namespace (`NotValidCurrentPageException`, `OutOfRangeCurrentPageException` and the others) have been removed. Use the ones in the `Pagerfanta\Exception` namespace instead.
  * `AsyncPager` no longer accepts the deprecated boolean arguments of `setCurrentPage()`, and `getAdapter()` returns a Pagerfanta adapter holding the already loaded results instead of the asynchronous adapter.
* The serializer mapping of the job events uses PHP attributes instead of Doctrine annotations.
* The following classes are now marked as `@internal`: they are not part of the public API and they may change in any release. If your code uses them, stop using them before upgrading.
  * `Webgriffe\Esb\ProducerInstance`, `Webgriffe\Esb\WorkerInstance` and `Webgriffe\Esb\WorkerInstanceInterface`.
  * `Webgriffe\Esb\FlowExtension` and `Webgriffe\Esb\FlowConfiguration`.
  * `Webgriffe\Esb\Service\ElasticSearch`, whose `bulkIndexJobs()` method has also been removed.
  * The web console support classes: `Webgriffe\Esb\Console\Controller\AbstractController`, `Webgriffe\Esb\Console\ContainerExtension`, `Webgriffe\Esb\Console\ClassTwigExtension`, `Webgriffe\Esb\Console\PagerfantaTwigExtension`, `Webgriffe\Esb\Console\Pager\AmpElasticsearchUriSearchAdapter` and `Webgriffe\Esb\Console\Pager\AsyncPagerAdapterInterface`.
