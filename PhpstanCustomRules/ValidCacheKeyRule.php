<?php

declare(strict_types=1);

namespace RichId\CacheBundle\PhpstanCustomRules;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\NullsafeMethodCall;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt\Return_;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\Type\ObjectType;
use RichId\CacheBundle\Domain\Cache\CacheKey;
use RichId\CacheBundle\Domain\Cache\EscapedCacheKey;

/** @implements Rule<Node> */
final class ValidCacheKeyRule implements Rule
{
    /** interface => [méthode => single|list|keys|singleOrList] */
    private const DEFAULT_METHODS = [
        'Symfony\Contracts\Cache\CacheInterface'          => [
            'get'    => 'single',
            'delete' => 'single',
        ],
        'Symfony\Contracts\Cache\TagAwareCacheInterface'  => [
            'invalidateTags' => 'list',
        ],
        'Symfony\Contracts\Cache\ItemInterface'           => [
            'tag' => 'singleOrList',
        ],
        'Symfony\Contracts\Cache\NamespacedPoolInterface' => [
            'withSubNamespace' => 'single',
        ],
        'Psr\Cache\CacheItemPoolInterface'                => [
            'getItem'     => 'single',
            'hasItem'     => 'single',
            'deleteItem'  => 'single',
            'getItems'    => 'list',
            'deleteItems' => 'list',
        ],
        'Psr\SimpleCache\CacheInterface'                  => [
            'get'            => 'single',
            'set'            => 'single',
            'has'            => 'single',
            'delete'         => 'single',
            'getMultiple'    => 'list',
            'deleteMultiple' => 'list',
            'setMultiple'    => 'keys',
        ],
    ];

    /** @var array<string, array<string, string>> */
    private array $methods;

    /** @param array<string, array<string, string>> $extraMethods */
    public function __construct(array $extraMethods = [])
    {
        $this->methods = \array_replace_recursive(self::DEFAULT_METHODS, $extraMethods);
    }

    public function getNodeType(): string
    {
        return Node::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        return match (true) {
            $node instanceof MethodCall => $this->checkCacheCall($node, $scope),
            $node instanceof Return_ => $this->checkReturn($node, $scope),
            default => [],
        };
    }

    /** @return list<IdentifierRuleError> */
    private function checkCacheCall(MethodCall $node, Scope $scope): array
    {
        if (!$node->name instanceof Identifier || !isset($node->getArgs()[0])) {
            return [];
        }

        $method = $node->name->toString();
        $callerType = $scope->getType($node->var);
        $arg = $node->getArgs()[0]->value;

        foreach ($this->methods as $interface => $methods) {
            if (!isset($methods[$method])) {
                continue;
            }
            if (!(new ObjectType($interface))->isSuperTypeOf($callerType)
                ->yes()) {
                continue;
            }

            $ok = match ($methods[$method]) {
                'single' => $this->isEscaped($arg, $scope),
                'list' => $this->isEscapedList($arg, $scope, false),
                'keys' => $this->isEscapedList($arg, $scope, true),
                'singleOrList' => $this->isEscaped($arg, $scope) || $this->isEscapedList($arg, $scope, false),
            };

            return $ok ? [] : [
                RuleErrorBuilder::message(
                    \sprintf(
                        '%s::%s() : la clé/le tag doit passer par CacheKey::escape(), CacheKey::escapeAll() ou une méthode #[EscapedCacheKey].',
                        $interface,
                        $method,
                    )
                )
                    ->identifier('app.cacheKey.notEscaped')
                    ->build(),
            ];
        }

        return [];
    }

    /** @return list<IdentifierRuleError> */
    private function checkReturn(Return_ $node, Scope $scope): array
    {
        $function = $scope->getFunction();
        $class = $scope->getClassReflection();

        if (null === $function || null === $class || !self::hasAttribute($class->getNativeReflection(), $function->getName())) {
            return [];
        }

        if (null !== $node->expr && ($this->isEscaped($node->expr, $scope) || $this->isCacheKeyCall($node->expr, 'escapeAll'))) {
            return [];
        }

        return [
            RuleErrorBuilder::message(
                \sprintf(
                    '%s::%s() est marquée #[EscapedCacheKey] : chaque return doit passer par CacheKey::escape(), CacheKey::escapeAll() ou une méthode #[EscapedCacheKey].',
                    $class->getName(),
                    $function->getName(),
                )
            )
                ->identifier('app.cacheKey.attributeNotEscaped')
                ->build(),
        ];
    }

    private function isEscapedList(Expr $expr, Scope $scope, bool $checkKeys): bool
    {
        // escapeAll() échappe les valeurs, pas les index : valable seulement pour les listes de valeurs
        if (!$checkKeys && ($this->isCacheKeyCall($expr, 'escapeAll') || $this->isAttributedMethodCall($expr, $scope))) {
            return true;
        }

        if (!$expr instanceof Array_) {
            return false;
        }

        foreach ($expr->items as $item) {
            $target = $checkKeys ? $item?->key : $item?->value;
            if (null === $target || !$this->isEscaped($target, $scope)) {
                return false;
            }
        }

        return true;
    }

    private function isEscaped(Expr $expr, Scope $scope): bool
    {
        return $this->isCacheKeyCall($expr, 'escape') || $this->isAttributedMethodCall($expr, $scope);
    }

    private function isCacheKeyCall(Expr $expr, string $method): bool
    {
        return $expr instanceof StaticCall && $expr->class instanceof Name && $expr->class->toString() === CacheKey::class && $expr->name instanceof Identifier &&
               $expr->name->toString() === $method;
    }

    private function isAttributedMethodCall(Expr $expr, Scope $scope): bool
    {
        if (!($expr instanceof MethodCall || $expr instanceof NullsafeMethodCall || $expr instanceof StaticCall) || !$expr->name instanceof Identifier) {
            return false;
        }

        $callerType = $expr instanceof StaticCall ? ($expr->class instanceof Name ? $scope->resolveTypeByName($expr->class) : $scope->getType($expr->class)) : $scope->getType(
            $expr->var
        );

        $method = $scope->getMethodReflection($callerType, $expr->name->toString());

        return null !== $method && self::hasAttribute(
                $method->getDeclaringClass()
                    ->getNativeReflection(),
                $method->getName()
            );
    }

    private static function hasAttribute(\ReflectionClass $class, string $method): bool
    {
        return $class->hasMethod($method) && [] !== $class->getMethod($method)
                ->getAttributes(EscapedCacheKey::class);
    }
}
