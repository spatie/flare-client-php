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
        $arguments = array_map(
            fn ($argument) => is_array($argument) ? implode(',', $argument) : (string) $argument,
            array_values(array_filter($this->namedArguments())),
        );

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

        return array_merge($arguments, $options);
    }

    /**
     * Symfony Console before 8.2 keeps positional ArrayInput values, like
     * new ArrayInput(['migrate', 'name' => 'users']), under their integer key
     * instead of the argument they fill. Bind them to that argument so the
     * arguments keep their definition order.
     *
     * @return array<int|string, mixed>
     */
    protected function namedArguments(): array
    {
        $arguments = $this->input->getArguments();

        $names = array_values(array_filter(array_keys($arguments), is_string(...)));

        foreach ($arguments as $key => $value) {
            if (is_int($key) && isset($names[$key])) {
                $arguments[$names[$key]] = $value;

                unset($arguments[$key]);
            }
        }

        return $arguments;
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
