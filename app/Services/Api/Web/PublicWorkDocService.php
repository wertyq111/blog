<?php

namespace App\Services\Api\Web;

use App\Models\Admin\WorkDoc;
use App\Models\Admin\WorkDocCategory;
use Carbon\Carbon;
use Illuminate\Support\Collection;

class PublicWorkDocService
{
    /**
     * 获取公开开发文档目录树与标签统计。
     *
     * @param string|null $keyword
     * @param string|null $tag
     * @return array
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/11
     */
    public function getTree(?string $keyword = null, ?string $tag = null): array
    {
        $normalizedKeyword = trim((string) $keyword);
        $normalizedTag = trim((string) $tag);

        $activeCategoryMap = $this->loadActiveCategoryMap();
        $validCategoryMap = $this->filterValidCategories($activeCategoryMap);
        $validCategoryIds = array_merge([0], array_keys($validCategoryMap));

        $summaryQuery = WorkDoc::query()
            ->select([
                'id',
                'category_id',
                'title',
                'template_type',
                'tags',
                'priority',
                'source',
                'is_pin',
                'updated_at',
            ])
            ->where('status', 1)
            ->where('is_public', 1)
            ->whereIn('category_id', $validCategoryIds)
            ->orderBy('is_pin', 'desc')
            ->orderBy('priority', 'desc')
            ->orderBy('updated_at', 'desc')
            ->orderBy('id', 'desc');

        if ($normalizedKeyword === '') {
            $allPublicDocs = $summaryQuery->get();
            $tagStats = $this->aggregateTags($allPublicDocs);
            $matchedDocs = $this->filterDocsByTag($allPublicDocs, $normalizedTag);
        } else {
            $allTagDocs = WorkDoc::query()
                ->select(['id', 'tags'])
                ->where('status', 1)
                ->where('is_public', 1)
                ->whereIn('category_id', $validCategoryIds)
                ->get();
            $tagStats = $this->aggregateTags($allTagDocs);

            $likePattern = $this->buildLikePattern($normalizedKeyword);
            $summaryQuery->where(function ($subQuery) use ($likePattern) {
                $subQuery->whereRaw("title LIKE ? ESCAPE '!'", [$likePattern])
                    ->orWhereRaw("content LIKE ? ESCAPE '!'", [$likePattern]);
            });

            $keywordMatchedDocs = $summaryQuery->get();
            $matchedDocs = $this->filterDocsByTag($keywordMatchedDocs, $normalizedTag);
        }

        $docsByCategory = [];
        foreach ($matchedDocs as $docModel) {
            $categoryId = (int) $docModel->category_id;
            $docsByCategory[$categoryId][] = $this->formatDocSummary($docModel);
        }

        $childrenByParent = [];
        foreach ($validCategoryMap as $categoryModel) {
            $parentId = (int) $categoryModel->parent_id;
            $childrenByParent[$parentId][] = $categoryModel;
        }

        $categoryTree = $this->buildCategoryTree(0, $childrenByParent, $docsByCategory);
        $uncategorizedDocs = $docsByCategory[0] ?? [];

        return [
            'categories' => $categoryTree,
            'uncategorizedDocs' => $uncategorizedDocs,
            'tags' => $tagStats,
            'total' => $matchedDocs->count(),
        ];
    }

    /**
     * 按公开可见性规则查找单篇公开文档模型。
     *
     * @param int $id
     * @return WorkDoc|null
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/11
     */
    public function findPublicDoc(int $id): ?WorkDoc
    {
        $resolved = $this->findPublicDocWithPath($id);

        return $resolved !== null ? $resolved['doc'] : null;
    }

    /**
     * 获取单篇公开文档的白名单详情数据。
     *
     * @param int $id
     * @return array|null
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/11
     */
    public function getPublicDocDetail(int $id): ?array
    {
        $resolved = $this->findPublicDocWithPath($id);
        if ($resolved === null) {
            return null;
        }

        /** @var WorkDoc $docModel */
        $docModel = $resolved['doc'];
        /** @var array<int, array{id: int, name: string}> $categoryPath */
        $categoryPath = $resolved['categoryPath'];

        return [
            'id' => (int) $docModel->id,
            'categoryId' => (int) $docModel->category_id,
            'categoryPath' => $categoryPath,
            'title' => (string) $docModel->title,
            'content' => (string) $docModel->content,
            'templateType' => (string) ($docModel->template_type ?? ''),
            'tags' => $this->normalizeTags($docModel->tags),
            'priority' => (int) $docModel->priority,
            'source' => (string) ($docModel->source ?? ''),
            'isPin' => (int) $docModel->is_pin,
            'createTime' => $this->formatTimestamp($docModel, 'created_at'),
            'updateTime' => $this->formatTimestamp($docModel, 'updated_at'),
        ];
    }

    /**
     * 查找单篇满足可见性规则的公开文档及其完整分类路径。
     *
     * @param int $id
     * @return array{doc: WorkDoc, categoryPath: array<int, array{id: int, name: string}>}|null
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/11
     */
    private function findPublicDocWithPath(int $id): ?array
    {
        if ($id <= 0) {
            return null;
        }

        $docModel = WorkDoc::query()
            ->where('id', $id)
            ->where('status', 1)
            ->where('is_public', 1)
            ->first();

        if ($docModel === null) {
            return null;
        }

        $categoryId = (int) $docModel->category_id;
        if ($categoryId === 0) {
            return [
                'doc' => $docModel,
                'categoryPath' => [],
            ];
        }

        $activeCategoryMap = $this->loadActiveCategoryMap();
        $categoryPath = $this->resolveCategoryPath($categoryId, $activeCategoryMap);
        if ($categoryPath === null) {
            return null;
        }

        return [
            'doc' => $docModel,
            'categoryPath' => $categoryPath,
        ];
    }

    /**
     * 查询所有启用状态的分类并按 sort ASC, id DESC 建立索引映射。
     *
     * @return array<int, WorkDocCategory>
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/11
     */
    private function loadActiveCategoryMap(): array
    {
        $categories = WorkDocCategory::query()
            ->where('status', 1)
            ->orderBy('sort', 'asc')
            ->orderBy('id', 'desc')
            ->get();

        $categoryMap = [];
        foreach ($categories as $categoryModel) {
            $categoryMap[(int) $categoryModel->id] = $categoryModel;
        }

        return $categoryMap;
    }

    /**
     * 过滤出整条祖先链均存在、启用且无环的有效分类映射。
     *
     * @param array<int, WorkDocCategory> $activeCategoryMap
     * @return array<int, WorkDocCategory>
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/11
     */
    private function filterValidCategories(array $activeCategoryMap): array
    {
        $validCategoryMap = [];
        foreach ($activeCategoryMap as $categoryId => $categoryModel) {
            if ($this->resolveCategoryPath($categoryId, $activeCategoryMap) !== null) {
                $validCategoryMap[$categoryId] = $categoryModel;
            }
        }

        return $validCategoryMap;
    }

    /**
     * 解析分类从根节点到当前节点的路径，若断链、停用或存在环则返回 null。
     *
     * @param int $categoryId
     * @param array<int, WorkDocCategory> $activeCategoryMap
     * @return array<int, array{id: int, name: string}>|null
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/11
     */
    private function resolveCategoryPath(int $categoryId, array $activeCategoryMap): ?array
    {
        if ($categoryId === 0) {
            return [];
        }

        if ($categoryId < 0) {
            return null;
        }

        $reversedPath = [];
        $visited = [];
        $currentId = $categoryId;

        while ($currentId > 0) {
            if (isset($visited[$currentId]) || !isset($activeCategoryMap[$currentId])) {
                return null;
            }

            $visited[$currentId] = true;
            $categoryModel = $activeCategoryMap[$currentId];
            $reversedPath[] = [
                'id' => (int) $categoryModel->id,
                'name' => (string) $categoryModel->name,
            ];

            $currentId = (int) $categoryModel->parent_id;
        }

        if ($currentId !== 0) {
            return null;
        }

        return array_reverse($reversedPath);
    }

    /**
     * 递归构建目录树并自动裁剪无匹配文档的空分类分支。
     *
     * @param int $parentId
     * @param array<int, array<int, WorkDocCategory>> $childrenByParent
     * @param array<int, array<int, array>> $docsByCategory
     * @return array<int, array>
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/11
     */
    private function buildCategoryTree(int $parentId, array $childrenByParent, array $docsByCategory): array
    {
        $nodes = [];
        foreach ($childrenByParent[$parentId] ?? [] as $categoryModel) {
            $categoryId = (int) $categoryModel->id;
            $childNodes = $this->buildCategoryTree($categoryId, $childrenByParent, $docsByCategory);
            $categoryDocs = $docsByCategory[$categoryId] ?? [];

            if ($categoryDocs === [] && $childNodes === []) {
                continue;
            }

            $nodes[] = [
                'id' => $categoryId,
                'parentId' => (int) $categoryModel->parent_id,
                'name' => (string) $categoryModel->name,
                'icon' => (string) ($categoryModel->icon ?? ''),
                'description' => (string) ($categoryModel->description ?? ''),
                'sort' => (int) $categoryModel->sort,
                'docs' => $categoryDocs,
                'children' => $childNodes,
            ];
        }

        return $nodes;
    }

    /**
     * 按精确标签筛选文档集合。
     *
     * @param Collection $docs
     * @param string $tag
     * @return Collection
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/11
     */
    private function filterDocsByTag(Collection $docs, string $tag): Collection
    {
        if ($tag === '') {
            return $docs;
        }

        return $docs
            ->filter(fn (WorkDoc $docModel): bool => in_array($tag, $this->normalizeTags($docModel->tags), true))
            ->values();
    }

    /**
     * 基于全量有效公开文档统计标签频次并按 count DESC, name ASC 排序。
     *
     * @param Collection $docs
     * @return array<int, array{name: string, count: int}>
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/11
     */
    private function aggregateTags(Collection $docs): array
    {
        $counts = [];
        foreach ($docs as $docModel) {
            foreach ($this->normalizeTags($docModel->tags) as $tagName) {
                $counts[$tagName] = ($counts[$tagName] ?? 0) + 1;
            }
        }

        $tagStats = [];
        foreach ($counts as $name => $count) {
            $tagStats[] = [
                'name' => (string) $name,
                'count' => (int) $count,
            ];
        }

        usort($tagStats, static function (array $left, array $right): int {
            if ($left['count'] !== $right['count']) {
                return $right['count'] <=> $left['count'];
            }

            return strcmp($left['name'], $right['name']);
        });

        return $tagStats;
    }

    /**
     * 格式化单篇公开文档摘要（显式排除 content 与内部字段）。
     *
     * @param WorkDoc $docModel
     * @return array
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/11
     */
    private function formatDocSummary(WorkDoc $docModel): array
    {
        return [
            'id' => (int) $docModel->id,
            'categoryId' => (int) $docModel->category_id,
            'title' => (string) $docModel->title,
            'templateType' => (string) ($docModel->template_type ?? ''),
            'tags' => $this->normalizeTags($docModel->tags),
            'priority' => (int) $docModel->priority,
            'source' => (string) ($docModel->source ?? ''),
            'isPin' => (int) $docModel->is_pin,
            'updateTime' => $this->formatTimestamp($docModel, 'updated_at'),
        ];
    }

    /**
     * 归一化并去重单篇文档的标签列表。
     *
     * @param mixed $tags
     * @return array<int, string>
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/11
     */
    private function normalizeTags(mixed $tags): array
    {
        if (!is_array($tags)) {
            return [];
        }

        $normalized = [];
        foreach ($tags as $item) {
            if (!is_scalar($item)) {
                continue;
            }
            $trimmed = trim((string) $item);
            if ($trimmed !== '') {
                $normalized[] = $trimmed;
            }
        }

        return array_values(array_unique($normalized));
    }

    /**
     * 构造适用于 MySQL 与 SQLite 的 LIKE 匹配模式。
     *
     * 显式使用 ESCAPE '!' 避免 MySQL 与 SQLite 在反斜杠字面量转义上的差异，
     * 同时确保通配符 %、_ 以及转义符 ! 和反斜杠 \ 均按字面字符匹配。
     *
     * @param string $keyword
     * @return string
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/11
     */
    private function buildLikePattern(string $keyword): string
    {
        $escaped = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $keyword);

        return '%' . $escaped . '%';
    }

    /**
     * 将文档 Unix 时间戳列格式化为应用时区的标准时间字符串。
     *
     * @param WorkDoc $docModel
     * @param string $column
     * @return string
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/11
     */
    private function formatTimestamp(WorkDoc $docModel, string $column): string
    {
        $rawValue = $docModel->getAttributes()[$column] ?? null;
        if (is_numeric($rawValue)) {
            $timestamp = (int) $rawValue;

            return $timestamp > 0
                ? Carbon::createFromTimestamp($timestamp, config('app.timezone'))->format('Y-m-d H:i:s')
                : '';
        }

        $castValue = $docModel->{$column};
        if ($castValue instanceof \DateTimeInterface && $castValue->getTimestamp() > 0) {
            return Carbon::instance($castValue)->setTimezone(config('app.timezone'))->format('Y-m-d H:i:s');
        }

        return '';
    }
}
