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
use Neos\Media\Domain\Model\AssetInterface;
use Networkteam\Neos\Next\ContentRepository\NodesHelper;
use Networkteam\Neos\Next\Domain\Dto\SiteConfiguration;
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
     * @var bool
     */
    protected $assetsWereUpdated = false;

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

    public function assetWasUpdated(AssetInterface $asset): void
    {
        $this->systemLogger->debug('Handling assetWasUpdated for asset ' . $asset->getTitle());

        $this->assetsWereUpdated = true;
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
        if ($this->assetsWereUpdated) {
            // Assets could be embedded in any Node and changed without any changes to the node, so we have to
            // revalidate all Documents.
            $this->revalidateAllDocuments();
        }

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

        $this->postRevalidateRequest($siteConfiguration, $nodeInfos);

        foreach ($siteConfiguration->extraRevalidateSites as $siteNodeName) {
            $siteConfiguration = $this->sitesConfiguration->getSiteConfiguration($siteNodeName);

            $this->systemLogger->debug('Additionally notifying revalidate API of site ' . $siteNodeName, [
                'url' => $siteConfiguration->revalidateUrl,
            ]);

            $this->postRevalidateRequest($siteConfiguration, []);
        }
    }

    private function revalidateAllDocuments(): void
    {
        $notifiedRevalidateUrls = [];
        foreach ($this->sitesConfiguration->getConfiguredSiteNodeNames() as $siteNodeName) {
            $siteConfiguration = $this->sitesConfiguration->getSiteConfiguration($siteNodeName);

            // Sites without an own revalidate URI share the one of "_default", so only notify each URL once
            if (isset($notifiedRevalidateUrls[$siteConfiguration->revalidateUrl])) {
                continue;
            }
            $notifiedRevalidateUrls[$siteConfiguration->revalidateUrl] = true;

            $this->systemLogger->debug('Notifying revalidate API of site ' . $siteNodeName . ' about all documents', [
                'url' => $siteConfiguration->revalidateUrl,
            ]);

            $this->postRevalidateRequest($siteConfiguration, []);
        }
    }

    private function postRevalidateRequest(SiteConfiguration $siteConfiguration, array $nodeInfos): void
    {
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
