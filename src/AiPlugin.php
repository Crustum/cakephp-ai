<?php
declare(strict_types=1);

namespace Crustum\Ai;

use Cake\Console\CommandCollection;
use Cake\Container\ContainerInterface;
use Cake\Core\BasePlugin;
use Cake\Core\Configure;
use Cake\Core\ContainerApplicationInterface;
use Cake\Core\PluginApplicationInterface;
use Cake\Event\EventInterface;
use Crustum\Ai\Agents\ConversationTitleAgent;
use Crustum\Ai\Command\BakeAgentCommand;
use Crustum\Ai\Command\BakeAgentMiddlewareCommand;
use Crustum\Ai\Command\BakeToolCommand;
use Crustum\Ai\Command\ChatCommand;
use Crustum\Ai\Contracts\ConversationStore;
use Crustum\Ai\Registry\ProviderRegistry;
use Crustum\Ai\Storage\DatabaseConversationStore;
use Override;

/**
 * AI Plugin for CakePHP
 *
 * Provides AI capabilities through various providers (OpenAI, Anthropic, etc.).
 */
class AiPlugin extends BasePlugin
{
    /**
     * Plugin name
     */
    #[Override]
    protected ?string $name = 'Ai';

    /**
     * Do bootstrapping or not
     */
    #[Override]
    protected bool $bootstrapEnabled = true;

    /**
     * Load routes or not
     */
    #[Override]
    protected bool $routesEnabled = false;

    /**
     * Console middleware enabled
     */
    #[Override]
    protected bool $consoleEnabled = true;

    /**
     * HTTP middleware enabled
     */
    #[Override]
    protected bool $middlewareEnabled = false;

    /**
     * Register plugin services in the container.
     *
     * The conversation title agent is registered transiently because agents
     * carry per-use runtime state and apps may bind their own over this default.
     *
     * @param \Cake\Container\ContainerInterface $container Container instance
     * @return void
     */
    public function services(ContainerInterface $container): void
    {
        $container->addShared(ProviderRegistry::class);

        $container->addShared(ConversationStore::class, DatabaseConversationStore::class);

        $container->addShared(AiManager::class)
            ->addArgument(ProviderRegistry::class);

        $container->add(ConversationTitleAgent::class);
    }

    /**
     * Bootstrap plugin
     *
     * @param \Cake\Core\PluginApplicationInterface $app Application instance
     * @return void
     */
    #[Override]
    public function bootstrap(PluginApplicationInterface $app): void
    {
        parent::bootstrap($app);

        if (!Configure::check('Ai')) {
            if (file_exists(CONFIG . 'ai.php')) {
                Configure::load('ai', 'default');
            } elseif (file_exists($this->getConfigPath() . 'ai.php')) {
                Configure::load('Crustum/Ai.ai', 'default', false);
            }
        }

        if (!$app instanceof ContainerApplicationInterface) {
            return;
        }

        $app->getEventManager()->on(
            'Application.buildContainer',
            function (EventInterface $event): void {
                $container = $event->getResult();
                if (!$container instanceof ContainerInterface) {
                    $container = $event->getData('container');
                }

                if ($container instanceof ContainerInterface) {
                    Ai::setContainer($container);
                }
            },
        );
    }

    /**
     * Register Ai console and bake commands.
     *
     * @param \Cake\Console\CommandCollection $commands Command collection
     * @return \Cake\Console\CommandCollection
     */
    #[Override]
    public function console(CommandCollection $commands): CommandCollection
    {
        $commands = parent::console($commands);

        $commands->add(ChatCommand::defaultName(), ChatCommand::class);
        $commands->add(BakeAgentCommand::defaultName(), BakeAgentCommand::class);
        $commands->add(BakeToolCommand::defaultName(), BakeToolCommand::class);
        $commands->add(BakeAgentMiddlewareCommand::defaultName(), BakeAgentMiddlewareCommand::class);

        return $commands;
    }

    /**
     * Get plugin name
     *
     * @return string
     */
    #[Override]
    public function getName(): string
    {
        return $this->name;
    }
}
