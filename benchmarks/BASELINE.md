# Benchmarks

```bash
composer bench            # run the suite
composer bench:baseline   # record a baseline on this machine
composer bench:compare    # compare with it
```

Times depend on the machine and the PHP version, so only compare runs from the same
one. Turn Xdebug off. The baseline is stored in `.phpbench/`, which Git ignores;
`phpbench.json` holds the settings.

On a pull request, the CI job "Benchmarks (vs base)" compares with the base branch.
