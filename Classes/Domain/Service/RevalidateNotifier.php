<?php

namespace Networkteam\Neos\Next\Domain\Service;

use Neos\Flow\Annotations as Flow;
use Neos\ContentRepository\Domain\Utility\NodePaths;
use Neos\Eel\FlowQuery\FlowQuery;
use GuzzleHttp\Client;
use Neos\ContentRepository\Domain\Model\NodeInterface;
use Neos\ContentRepository\Domain\Model\Workspace;
use Neos\Flow\Mvc\Routing\Dto\ResolveResult;
use Neos\Flow\Mvc\Routing\Dto\RouteParameters;
use Neos\Flow\ObjectManagement\ObjectManagerInterface;
use Neos\ContentRepository\Domain\Factory\NodeFactory;
use Neos\ContentRepository\Domain\Model\NodeData;
use Neos\ContentRepository\Domain\Service\ContentDimensionPresetSourceInterface;
use Neos\Media\Domain\Model\AssetInterface;
use Neos\Neos\Domain\Service\ContentContextFactory;
use Neos\Neos\Domain\Strategy\AssetUsageInNodePropertiesStrategy;
use Networkteam\Neos\Next\ContentRepository\NodesHelper;
use Psr\Log\LoggerInterface;

/**
 * The RevalidateNotifier is responsible for sending a request to the Next.js server after changed nodes were
 * published to the live workspace.
 *
 * The revalidate API in Next.js will then invalidate static paths and re-render them.
 *
 * @Flow\Scope("singleton")
 */
class RevalidateNotifier
{

    /**
     * @var Client
     */
    protected $client;

    /**
     * @Flow\Inject
     * @var SitesConfiguration
     */
    protected $sitesConfiguration;

    /**
     * @var array
     */
    protected $documentNodesToRevalidate = [];

    /**
     * @Flow\Inject
     * @var LoggerInterface
     */
    protected $systemLogger;

    /**
     * @Flow\Inject
     * @var ObjectManagerInterface
     */
    protected $objectManager;

    /**
     * @var string
     */
    protected $removedDocumentsRoutePaths = [];

    /**
     * @Flow\Inject
     * @var AssetUsageInNodePropertiesStrategy
     */
    protected $assetUsageInNodePropertiesStrategy;

    /**
     * @Flow\Inject
     * @var ContentContextFactory
     */
    protected $contentContextFactory;

    /**
     * @Flow\Inject
     * @var NodeFactory
     */
    protected $nodeFactory;

    /**
     * @Flow\Inject
     * @var ContentDimensionPresetSourceInterface
     */
    protected $contentDimensionPresetSource;

    public function __construct()
    {
        $this->client = new Client();
    }

    public function nodeWillBePublished(NodeInterface $node, Workspace $targetWorkspace = null): void
    {
        $this->systemLogger->debug('Handling nodeWillBePublished for node ' . $node->getContextPath() . ' in target workspace ' . ($targetWorkspace ? $targetWorkspace->getName() : '<none>'));

        if ($targetWorkspace !== null && $targetWorkspace->isPublicWorkspace()) {
            $this->addNodeToRevalidate($node);
        }
    }

    public function nodeWasPublished(NodeInterface $node, Workspace $targetWorkspace = null): void
    {

    }

    /**
     * Revalidate all live documents that use the asset (or one of its variants) in a node property.
     *
     * Assets are not workspace-aware, so an update (e.g. replacing the resource, which changes the public URL and
     * removes the old resource) is immediately visible in live without a node being published.
     */
    public function assetWasUpdated(AssetInterface $asset): void
    {
        $this->systemLogger->debug('Handling assetUpdated for asset ' . $asset->getTitle());

        /** @var NodeData $nodeData */
        foreach ($this->assetUsageInNodePropertiesStrategy->getRelatedNodes($asset) as $nodeData) {
            $workspace = $nodeData->getWorkspace();
            if ($workspace === null || !$workspace->isPublicWorkspace()) {
                continue;
            }

            $context = $this->contentContextFactory->create([
                'workspaceName' => $workspace->getName(),
                'dimensions' => $this->getDimensionsWithFallbacks($nodeData->getDimensionValues()),
                'invisibleContentShown' => true,
            ]);

            $node = $this->nodeFactory->createFromNodeData($nodeData, $context);
            if ($node === null) {
                continue;
            }

            $this->addNodeToRevalidate($node);
        }
    }

    /**
     * Expand the dimension values of a node data to the fallback chain of the matching preset, so that parent
     * documents in a fallback dimension can be found.
     *
     * @param array<string, string[]> $dimensionValues
     * @return array<string, string[]>
     */
    private function getDimensionsWithFallbacks(array $dimensionValues): array
    {
        $presets = $this->contentDimensionPresetSource->getAllPresets();

        $dimensions = [];
        foreach ($dimensionValues as $dimensionName => $values) {
            $dimensions[$dimensionName] = $values;
            foreach ($presets[$dimensionName]['presets'] ?? [] as $preset) {
                if (($preset['values'][0] ?? null) === ($values[0] ?? null)) {
                    $dimensions[$dimensionName] = $preset['values'];
                    break;
                }
            }
        }

        return $dimensions;
    }

    private function addNodeToRevalidate(NodeInterface $node): void
    {
        $q = new FlowQuery([$node]);
        /** @var NodeInterface $documentNode */
        $documentNode = $q->closest('[instanceof Neos.Neos:Document]')->get(0);

        if ($documentNode === null) {
            $this->systemLogger->warning('Document node for' . $node->getContextPath() . ' not found');
            return;
        }

        $documentContextPath = $documentNode->getContextPath();
        if (isset($this->documentNodesToRevalidate[$documentContextPath])) {
            return;
        }

        $this->documentNodesToRevalidate[$documentContextPath] = true;

        // Remember the route path for the document node that will be removed or was hidden after publishing!
        if ($documentNode->isRemoved() || $documentNode->isHidden()) {
            $this->systemLogger->debug('Document node is removed or was hidden, so we better find the route path for it - NOW!');
            $this->removedDocumentsRoutePaths[$documentContextPath] = $this->getRoutePath($documentContextPath);
        }
    }

    public function shutdownObject(): void
    {
        $this->commit();
    }

    /**
     * Notify the revalidation service about the changed nodes
     *
     * @throws \Networkteam\Neos\Next\Exception
     */
    private function commit(): void
    {
        if (count($this->documentNodesToRevalidate) === 0) {
            return;
        }

        $nodeInfos = [];

        $contextPath = '';
        foreach ($this->documentNodesToRevalidate as $contextPath => $_) {
            // The route path might be already generated, because the node was removed.
            // Otherwise, we generate it now. Because if a node is created, moved or URI segment changed, it has to be
            // published for the routing to be complete.
            $routePath = $this->removedDocumentsRoutePaths[$contextPath] ?? $this->getRoutePath($contextPath);
            if ($routePath !== null) {
                $nodeInfos[] = [
                    'routePath' => $routePath
                ];
            }
        }


        $siteNodeName = NodesHelper::getSiteNodeNameFromContextPath($contextPath);
        $siteConfiguration = $this->sitesConfiguration->getSiteConfiguration($siteNodeName);

        $this->systemLogger->debug('Notifying revalidate API about ' . count($this->documentNodesToRevalidate) . ' changed nodes', [
            'documents' => $nodeInfos,
            'url' => $siteConfiguration->revalidateUrl,
        ]);

        try {
            $this->client->post($siteConfiguration->revalidateUrl, [
                'headers' => [
                    'Authorization' => 'Bearer ' . $siteConfiguration->revalidateToken
                ],
                'json' => [
                    'documents' => $nodeInfos
                ]
            ]);
        } catch (\Exception $e) {
            $this->systemLogger->error('Error notifying revalidate API', [
                'exception' => $e,
                'url' => $siteConfiguration->revalidateUrl
            ]);
        }

        foreach ($siteConfiguration->extraRevalidateSites as $siteNodeName) {
            $siteConfiguration = $this->sitesConfiguration->getSiteConfiguration($siteNodeName);

            $this->systemLogger->debug('Additionally notifying revalidate API of site ' . $siteNodeName, [
                'url' => $siteConfiguration->revalidateUrl,
            ]);

            try {
                $this->client->post($siteConfiguration->revalidateUrl, [
                    'headers' => [
                        'Authorization' => 'Bearer ' . $siteConfiguration->revalidateToken
                    ],
                    'json' => [
                        'documents' => []
                    ]
                ]);
            } catch (\Exception $e) {
                $this->systemLogger->error('Error additionally notifying revalidate API', [
                    'exception' => $e,
                    'url' => $siteConfiguration->revalidateUrl
                ]);
            }
        }
    }

    private function getRoutePath(string $contextPath): ?string
    {
        $routePartHandler = $this->objectManager->get(\Neos\Neos\Routing\FrontendNodeRoutePartHandlerInterface::class);
        $routePartHandler->setName('node');

        // TODO Set host by domain for site of node
        $routeParameters = RouteParameters::createEmpty()->withParameter('requestUriHost', 'localhost');

        $contextPathParts = NodePaths::explodeContextPath($contextPath);

        // TODO We might want to revalidate _all_ fallbacks for the dimension value (or all dimension combinations to be sure)
        $liveContextPath = NodePaths::generateContextPath($contextPathParts['nodePath'], 'live', $contextPathParts['dimensions']);

        $values = [
            'node' => $liveContextPath
        ];

        // TODO Check if we can construct an ad-hoc ControllerContext and use uriFor
        $result = $routePartHandler->resolveWithParameters($values, $routeParameters);

        $this->systemLogger->debug('Building URL for Node with context path ' . $liveContextPath, [
            'result' => ($result instanceof ResolveResult) ? $result->getResolvedValue() : $result,
        ]);

        if (!($result instanceof ResolveResult)) {
            return null;
        }

        return '/' . $result->getResolvedValue();
    }


}
