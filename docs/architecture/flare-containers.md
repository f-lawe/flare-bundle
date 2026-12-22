# Flare service containers

## Purpose

`DryRunContainer` and `RuntimeContainer` adapt Spatie Flare Client's service registration to Symfony's dependency injection container. Both are internal to the bundle and serve different phases; neither replaces the Symfony container.

Related code:

- [DryRunContainer](../../src/Support/DryRunContainer.php)
- [RuntimeContainer](../../src/Support/RuntimeContainer.php)
- [FlareFactory](../../src/FlareFactory.php)
- [FlareBundle](../../src/FlareBundle.php)

## 1. Discover service definitions

`FlareFactory::discoverServices()` creates a `DryRunContainer`, creates a `FlareProvider` with it, and calls `register()`.

During registration, the provider supplies service builders to `singleton()` and `bind()`. `DryRunContainer` overrides both methods:

- it does not retain or invoke the builders;
- it records each service ID and whether it is shared: `true` for `singleton()`, `false` for `bind()`.

`FlareBundle::loadExtension()` uses this map to declare the services in Symfony. Each service uses `RuntimeContainer::build()` as its factory and receives the discovered sharing flag through `share()`.

Discovery is not entirely side-effect free: provider registration can execute registration-level code and change PHP settings. In particular, `discoverServices()` restores `zend.exception_ignore_args` in a `finally` block. Service builders themselves must remain uninvoked during this phase.

## 2. Build services at runtime

The `RuntimeContainer` constructor creates another `FlareProvider` with the same configuration and calls `register()`. Unlike the dry-run container, it retains the actual builders registered by the provider.

When Symfony resolves a service:

1. Symfony calls `RuntimeContainer::build($id)`.
2. `build()` selects the builder from the singleton or non-shared definitions and invokes it.
3. The builder resolves its dependencies through `RuntimeContainer`.
4. `resolve()` asks the Symfony service locator first, then falls back to Spatie's parent container.

For services exposed through Symfony, `build()` does not cache instances itself. Symfony owns their lifecycle and sharing. The service locator allows Flare's builders to resolve the same Symfony-managed services instead of creating an independent object graph.

## 3. Boot the provider

Symfony configures the `Flare` service with `RuntimeContainer::bootProvider()`. This boots the provider's recorders when Flare is created. The provider reference is then cleared, so subsequent calls are no-ops.

## Change checklist

- Keep discovery and runtime provider registration aligned: the same configuration must produce the same service IDs and sharing flags.
- Do not invoke service builders in `DryRunContainer`.
- Preserve Symfony's ownership of service instances and sharing.
- Keep the Symfony service locator aligned with discovered services when changing the wiring in `FlareBundle`.
- Account for side effects caused during provider registration, not only inside service builders.
