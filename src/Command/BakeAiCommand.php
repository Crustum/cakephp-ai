<?php
declare(strict_types=1);

namespace Crustum\Ai\Command;

use Bake\Command\BakeCommand;
use Bake\Utility\TemplateRenderer;
use Cake\Console\ConsoleIo;
use Cake\Console\ConsoleOptionParser;
use Cake\Core\Configure;
use Override;

/**
 * Shared bake generator for Ai stubs.
 */
abstract class BakeAiCommand extends BakeCommand
{
    /**
     * Human label for log output (e.g. agent, tool).
     *
     * @return string
     */
    abstract protected function typeLabel(): string;

    /**
     * TemplateRenderer path under Crustum/Ai (e.g. Agent/agent).
     *
     * @return string
     */
    abstract protected function templateName(): string;

    /**
     * Optional class name suffix (e.g. Tool). Empty string to skip.
     *
     * @return string
     */
    protected function classSuffix(): string
    {
        return '';
    }

    /**
     * @inheritDoc
     */
    public function execute(): ?int
    {
        $name = $this->args->getArgumentAt(0);
        if ($name === null || $name === '') {
            $this->io->error(sprintf('<error>You must provide a %s name.</error>', $this->typeLabel()));
            $this->io->out(sprintf('Example: bin/cake %s Example', static::defaultName()));

            return static::CODE_ERROR;
        }

        $name = $this->getNameWithoutPrefix($name);
        $suffix = $this->classSuffix();
        if ($suffix !== '' && !str_ends_with($name, $suffix)) {
            $name .= $suffix;
        }

        $content = $this->getContent($name);
        if ($content === false || $content === '') {
            $this->io->error(sprintf(
                "<warning>No generated content for '%s', not generating template.</warning>",
                $name,
            ));

            return static::CODE_ERROR;
        }

        $this->bake($name, $content);

        return static::CODE_SUCCESS;
    }

    /**
     * Write the generated class file.
     *
     * @param string $name Class name
     * @param string|bool $content Generated content
     * @return void
     */
    public function bake(string $name, string|bool $content): void
    {
        $path = $this->getPath();
        $filename = $path . $name . '.php';
        $this->io->out("\n" . sprintf('Baking %s class for %s...', $this->typeLabel(), $name), 1, ConsoleIo::QUIET);

        if (is_string($content) && $this->args->getOption('verbose')) {
            $this->io->out($content);
        }

        if (is_string($content)) {
            $forceOption = $this->args->getOption('force');
            $force = is_bool($forceOption) && $forceOption;
            $this->io->createFile($filename, $content, $force);
        }

        $this->deleteEmptyFile($path . '.gitkeep');
    }

    /**
     * Render template content for the class.
     *
     * @param string $name Class name
     * @return string|bool
     */
    public function getContent(string $name): string|bool
    {
        $namespace = Configure::read('App.namespace');

        if ($this->plugin) {
            $namespace = $this->pluginNamespace($this->plugin);
        }

        $namespace .= '\\' . str_replace('/', '\\', rtrim($this->pathFragment, '/'));

        $vars = [
            'namespace' => $namespace,
            'class' => $name,
        ];

        $themeOption = $this->args->getOption('theme');
        $theme = is_string($themeOption) ? $themeOption : null;
        $renderer = new TemplateRenderer($theme);
        $renderer->set('plugin', $this->plugin);
        $renderer->set($vars);

        return $renderer->generate('Crustum/Ai.' . $this->templateName());
    }

    /**
     * @inheritDoc
     */
    #[Override]
    public function getPath(): string
    {
        $path = APP . $this->pathFragment;
        if ($this->plugin) {
            $path = $this->pluginPath($this->plugin) . 'src/' . $this->pathFragment;
        }

        $prefix = $this->getPrefix();
        if ($prefix !== '' && $prefix !== '0') {
            $path .= $prefix . DIRECTORY_SEPARATOR;
        }

        return str_replace('/', DIRECTORY_SEPARATOR, $path);
    }

    /**
     * @inheritDoc
     */
    #[Override]
    protected function buildOptionParser(ConsoleOptionParser $parser): ConsoleOptionParser
    {
        $parser = $this->setCommonOptions($parser);
        $parser->setDescription(static::getDescription())
            ->addArgument('name', [
                'help' => sprintf('Name of the %s class to generate.', $this->typeLabel()),
                'required' => true,
            ]);

        return $parser;
    }
}
