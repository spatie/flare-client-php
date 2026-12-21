<?php

namespace Spatie\FlareClient\AttributesProviders;

use Spatie\FlareClient\Contracts\CommandAttributesProvider;
use Symfony\Component\Console\Input\InputInterface;

class SymfonyInputCommandAttributesProvider implements CommandAttributesProvider
{
    public function __construct(
        protected InputInterface $input,
        protected string $command,
        protected ?string $commandClass = null,
    ) {
    }

    public function toArray(): array
    {
        return [
            'process.command_args' => $this->getArguments(),
        ];
    }

    public function command(): string
    {
        return $this->command;
    }

    public function commandClass(): ?string
    {
        return $this->commandClass;
    }

    /** @return array<int, string> */
    protected function getArguments(): array
    {
        return array_merge($this->arguments(), $this->options());
    }

    /** @return array<int, string> */
    protected function arguments(): array
    {
        $arguments = $this->input->getArguments();

        $names = array_values(array_filter(array_keys($arguments), is_string(...)));

        foreach ($arguments as $key => $value) {
            if (is_int($key) && isset($names[$key]) && $arguments[$names[$key]] === null) {
                $arguments[$names[$key]] = $value;

                unset($arguments[$key]);
            }
        }

        return array_map(
            fn ($argument) => is_array($argument) ? implode(',', $argument) : (string) $argument,
            array_values(array_filter($arguments)),
        );
    }

    /** @return array<int, string> */
    protected function options(): array
    {
        $options = [];

        foreach ($this->input->getOptions() as $key => $option) {
            if ($option === null || $option === false) {
                continue;
            }

            if ($option === true) {
                $options[] = "--{$key}";

                continue;
            }

            if (is_array($option)) {
                $option = implode(',', $option);
            }

            $options[] = "--{$key}={$option}";
        }

        return $options;
    }

    public function entryPointHandlerName(): ?string
    {
        return $this->commandClass;
    }

    public function entryPointHandlerType(): ?string
    {
        return 'symfony_command';
    }

    public function entryPointHandlerIdentifier(): ?string
    {
        return $this->command;
    }
}
