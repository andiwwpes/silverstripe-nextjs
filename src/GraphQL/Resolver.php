<?php


namespace SilverStripe\NextJS\GraphQL;


use GraphQL\Type\Definition\ResolveInfo;
use SilverStripe\CMS\Controllers\RootURLController;
use SilverStripe\Core\ClassInfo;
use SilverStripe\NextJS\Model\StaticBuild;
use SilverStripe\CMS\Model\SiteTree;
use SilverStripe\Control\Director;
use SilverStripe\GraphQL\QueryHandler\SchemaConfigProvider;
use SilverStripe\GraphQL\Schema\DataObject\InheritanceChain;
use SilverStripe\GraphQL\Schema\Exception\SchemaBuilderException;
use SilverStripe\NextJS\Services\FragmentBuilder;
use SilverStripe\ORM\DataObject;
use SilverStripe\Versioned\Versioned;
use Exception;
use ReflectionException;

class Resolver
{
    /**
     * @param $obj
     * @param array $args
     * @param array $context
     * @return array
     * @throws SchemaBuilderException
     */
    public static function resolveStaticBuild($obj, array $args = [], array $context = []): array
    {
        Director::config()->set('alternate_base_url', '');
        $result = [
            'typeAncestry' => [],
            'links' => []
        ];
        $config = SchemaConfigProvider::get($context);
        $typeMapping = $config->get('typeMapping');

        foreach ($typeMapping as $class => $typeName) {
            $ancestralModels = InheritanceChain::create($class)
                ->getAncestralModels();
            $classes = array_filter(
                $ancestralModels,
                function ($ancestor) use ($class) {
                    return !in_array($ancestor, [DataObject::class, $class]);
                }
            );
            $ancestry = array_map(function ($ancestor) use ($config) {
                return $config->getTypeNameForClass($ancestor);
            }, array_reverse($classes));
            $result['typeAncestry'][] = [
                'type' => $config->getTypeNameForClass($class),
                'ancestry' => array_reverse($ancestry),
            ];
        }


        if(class_exists(Versioned::class)) {
            Versioned::set_stage(Versioned::LIVE);
        }

        $pages = StaticBuild::currentBuild()->getCollection();
        foreach ($pages as $page) {
            $result['links'][] = [
                'link' => $page->CleanLink,
            ];
        }

        return $result;
    }

    /**
     * @param $obj
     * @param array $args
     * @param array $context
     * @return array
     * @throws Exception
     * @throws SchemaBuilderException
     */
    public static function resolveTypesForLinks($obj, array $args, array $context): array
    {
        $links = $args['links'];
        $config = SchemaConfigProvider::get($context);

        // Load the page tree once and resolve links in memory. get_by_link()
        // issued one query per link (776 for 270 links on Griffin's); the
        // fallback below keeps its edge cases (locale prefixes, aliases).
        $byParent = [];
        $pages = SiteTree::get()->toArray();
        foreach ($pages as $page) {
            $byParent[(int) $page->ParentID][strtolower((string) $page->URLSegment)] = $page;
        }
        $homeSlug = strtolower(RootURLController::get_homepage_link());
        $homePage = $byParent[0][$homeSlug] ?? null;

        $resolve = static function (string $link) use ($byParent, $homePage) {
            $path = trim($link, '/');
            if ($path === '') {
                return $homePage;
            }

            $parentID = 0;
            $page = null;
            foreach (explode('/', $path) as $segment) {
                $key = strtolower($segment);
                if (!isset($byParent[$parentID][$key])) {
                    return null;
                }
                $page = $byParent[$parentID][$key];
                $parentID = (int) $page->ID;
            }

            return $page;
        };

        $result = [];
        foreach ($links as $link) {
            $page = $resolve($link);
            if (!$page) {
                // Preserve get_by_link() for links the tree cannot represent.
                $page = SiteTree::get_by_link($link);
            }
            if (!$page) {
                throw new Exception(
                    sprintf('Link %s could not be found', $link)
                );
            }
            $type = $config->getTypeNameForClass($page->ClassName);
            if (!$type) {
                throw new Exception(sprintf(
                    'No type found for %s',
                    $page->ClassName
                ));
            }
            $result[] = [
                'type' => $type,
                'link' => $link,
            ];
        }

        return $result;
    }

    /**
     * @param $obj
     * @param array $args
     * @param array $context
     * @param ResolveInfo $info
     * @return array
     * @throws SchemaBuilderException
     * @throws ReflectionException
     */
    public static function resolveGenerateFragments($obj, array $args, array $context, ResolveInfo $info): array
    {
        $baseClass = $args['baseClass'];
        $includeBase = $args['includeBase'] ?? true;
        $baseFields = $args['baseFields'] ?? [];
        $maxNesting = $args['maxNesting'];

        $result = [];

        if (!is_subclass_of($baseClass, DataObject::class)) {
            throw new Exception(sprintf(
                'Class %s is not a subclass of %s',
                $baseClass,
                DataObject::class
            ));
        }

        $config = SchemaConfigProvider::get($context);
        $subclasses = ClassInfo::subclassesFor($baseClass, $includeBase);
        $builder = FragmentBuilder::create($info->schema, $config, $baseFields);
        $builder->setMaxNesting($maxNesting);
        foreach ($subclasses as $class) {
            $type = $config->getTypeNameForClass($class);
            if (!$type) {
                continue;
            }
            try {
                // If the type isn't exposed, then it shouldn't be included.
                $info->schema->getType($type);
            } catch (Exception $e) {
                continue;
            }
            $fragment = $builder->getFragmentForClass($class);
            $result[] = [
                'type' => $type,
                'fragment' => $fragment,
            ];
        }

        return $result;
    }

}
