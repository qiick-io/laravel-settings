### Fixed

- **Undeclared key errors.** A typed read of an undeclared key repeats the key in its `InvalidArgumentException` only when the key is printable and at most 191 characters. Any other key gets `The settings key is not declared.`, so request text passed as a key can no longer add lines to a log or fill it.
