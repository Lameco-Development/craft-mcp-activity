<?php

namespace lameco\mcpactivity\controllers;

use Craft;
use craft\db\Query;
use craft\helpers\AdminTable;
use craft\helpers\DateTimeHelper;
use craft\helpers\Db;
use craft\helpers\Html;
use craft\helpers\Json;
use craft\helpers\UrlHelper;
use craft\web\Controller;
use DateTime;
use DateTimeZone;
use lameco\mcpactivity\log\CallRepository;
use lameco\mcpactivity\Plugin;
use lameco\mcpactivity\web\CallFormatter;
use yii\db\Expression;
use yii\web\NotFoundHttpException;
use yii\web\Response;

/**
 * The site-wide list of logged MCP calls and the detail screen of one call.
 */
class ActivityController extends Controller
{
    private const PER_PAGE = 50;
    private const MAX_PER_PAGE = 100;
    private const FILTERS = ['userId', 'client', 'capability', 'outcome', 'from', 'to', 'elementId', 'search'];
    private const OUTCOMES = ['success', 'toolError', 'protocolError'];
    // A personal access token may have no name; the app's self-reported clientInfo name stands in for it.
    private const APP_NAME = "COALESCE(NULLIF([[clientLabel]], ''), [[clientInfoName]])";

    public function beforeAction($action): bool
    {
        if (!parent::beforeAction($action)) {
            return false;
        }

        $this->requireCpRequest();
        if (!Plugin::isMcpEnabled()) {
            throw new NotFoundHttpException();
        }
        // Craft checks this permission itself for CP URLs under the plugin's handle, but not for action URLs.
        $this->requirePermission(Plugin::PERMISSION_ACCESS);

        return true;
    }

    public function actionIndex(): Response
    {
        $repository = $this->repository();

        // A GET form replaces the action URL's query string, which carries the path on sites without
        // pretty URLs, so the form repeats those parameters as hidden inputs.
        $formAction = UrlHelper::cpUrl('mcp-activity');
        parse_str((string)parse_url($formAction, PHP_URL_QUERY), $formParams);

        return $this->renderTemplate('mcp-activity/_index', [
            'formAction' => $formAction,
            'formParams' => $formParams,
            'filters' => $this->filterValues(),
            // One option per user, under the name of their latest call.
            'users' => $repository->query()
                ->select(['userLabel', 'userId'])
                ->where(['id' => $repository->query()
                    ->select(new Expression('MAX([[id]])'))
                    ->where(['not', ['userId' => null]])
                    ->groupBy('userId'),
                ])
                ->orderBy(['userLabel' => SORT_ASC, 'userId' => SORT_ASC])
                ->indexBy('userId')
                ->column(),
            'clients' => $this->distinct(new Expression(self::APP_NAME)),
            'capabilities' => $this->distinct('capability'),
            'outcomes' => array_combine(self::OUTCOMES, array_map(fn(string $outcome) => $this->outcomeLabel($outcome), self::OUTCOMES)),
        ]);
    }

    public function actionTableData(): Response
    {
        $this->requireAcceptsJson();

        $page = max(1, (int)$this->request->getParam('page', 1));
        $perPage = min(self::MAX_PER_PAGE, max(1, (int)$this->request->getParam('per_page', self::PER_PAGE)));
        $query = $this->filteredQuery();
        $total = (int)(clone $query)->count();

        $rows = $query
            ->orderBy(['dateCreated' => SORT_DESC, 'id' => SORT_DESC])
            ->offset(($page - 1) * $perPage)
            ->limit($perPage)
            ->all();

        return $this->asJson([
            'pagination' => AdminTable::paginationLinks($page, $total, $perPage),
            'data' => array_map(fn(array $row) => $this->tableRow($row), $rows),
        ]);
    }

    public function actionView(int $id): Response
    {
        $call = $this->repository()->query()->where(['id' => $id])->one();
        if ($call === null) {
            throw new NotFoundHttpException(Craft::t('mcp-activity', 'MCP call not found'));
        }

        $arguments = $call['arguments'] !== null ? Json::decode($call['arguments']) : null;
        $elements = $call['elements'] !== null ? Json::decode($call['elements']) : [];
        // A batch's elements and duration belong to the whole HTTP request, so every call of it shows the same.
        $requestCalls = $this->repository()->countForRequest((string)$call['requestUid']);

        return $this->asCpScreen()
            ->title(Craft::t('mcp-activity', 'MCP call {id}', ['id' => $id]))
            ->addCrumb(Craft::t('mcp-activity', 'MCP activity'), 'mcp-activity')
            ->contentTemplate('mcp-activity/_view', [
                'call' => $call,
                'date' => $this->formatDate($call['dateCreated']),
                'userHtml' => $this->formatter()->userHtml($call),
                'appLabel' => (string)$call['clientLabel'],
                'clientInfoLabel' => trim($call['clientInfoName'] . ' ' . $call['clientInfoVersion']),
                'outcomeLabel' => $this->outcomeLabel($call['outcome']),
                'errorMessage' => $this->errorMessage($call),
                'argumentsJson' => $arguments !== null
                    ? Json::encode($arguments, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
                    : null,
                'sharedLabel' => $requestCalls > 1
                    ? Craft::t('mcp-activity', 'Shared by the {count} calls of this request', ['count' => $requestCalls])
                    : null,
                'elementGroups' => $this->elementGroups(is_array($elements) ? $elements : []),
            ]);
    }

    private function repository(): CallRepository
    {
        return Craft::$container->get(CallRepository::class);
    }

    private function formatter(): CallFormatter
    {
        return Craft::$container->get(CallFormatter::class);
    }

    /**
     * @return array<string, string>
     */
    private function filterValues(): array
    {
        $values = [];
        foreach (self::FILTERS as $name) {
            $value = $this->request->getQueryParam($name);
            $value = is_scalar($value) ? (string)$value : '';
            // The app filter matches a stored label exactly, surrounding whitespace included.
            $values[$name] = $name === 'client' ? $value : trim($value);
        }

        return $values;
    }

    private function filteredQuery(): Query
    {
        $filters = $this->filterValues();
        $query = $this->repository()->query();

        if ($filters['userId'] !== '') {
            $query->andWhere(['userId' => (int)$filters['userId']]);
        }
        if ($filters['client'] !== '') {
            $query->andWhere(['=', new Expression(self::APP_NAME), $filters['client']]);
        }
        if ($filters['capability'] !== '') {
            $query->andWhere(['capability' => $filters['capability']]);
        }
        if ($filters['outcome'] !== '') {
            $query->andWhere(['outcome' => $filters['outcome']]);
        }
        if (($from = $this->startOfDay($filters['from'])) !== null) {
            $query->andWhere(['>=', 'dateCreated', Db::prepareDateForDb($from)]);
        }
        if (($to = $this->startOfDay($filters['to'])) !== null) {
            // The end date is inclusive: everything before the start of the next day.
            $query->andWhere(['<', 'dateCreated', Db::prepareDateForDb($to->modify('+1 day'))]);
        }
        if ($filters['elementId'] !== '') {
            $query->andWhere($this->repository()->elementCondition((int)$filters['elementId']));
        }
        if ($filters['search'] !== '') {
            $like = Craft::$app->getDb()->getIsPgsql() ? 'ilike' : 'like';
            $query->andWhere(['or',
                [$like, 'capability', $filters['search']],
                [$like, 'userLabel', $filters['search']],
                // The app name the App column and filter show, not only the client label.
                [$like, new Expression(self::APP_NAME), $filters['search']],
            ]);
        }

        return $query;
    }

    /**
     * A `Y-m-d` date as the start of that day in the system time zone; `null` when the value is no such date.
     */
    private function startOfDay(string $value): ?DateTime
    {
        // Checked before parsing: DateTime refuses input with NUL bytes by throwing.
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value)) {
            return null;
        }

        $date = DateTime::createFromFormat('!Y-m-d', $value, new DateTimeZone(Craft::$app->getTimeZone()));

        return $date !== false && $date->format('Y-m-d') === $value ? $date : null;
    }

    /**
     * @return list<string>
     */
    private function distinct(string|Expression $column): array
    {
        return $this->repository()->query()
            ->select(['value' => $column])
            ->distinct()
            ->where(['is not', $column, null])
            ->andWhere(['!=', $column, ''])
            ->orderBy(['value' => SORT_ASC])
            ->column();
    }

    /**
     * A row in the admin table's API format. The table renders column values as HTML but the title as text,
     * so only the columns are encoded.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function tableRow(array $row): array
    {
        $elements = $row['elements'] !== null ? Json::decode($row['elements']) : [];

        return [
            'id' => (int)$row['id'],
            'title' => $this->formatDate($row['dateCreated']),
            'url' => UrlHelper::cpUrl('mcp-activity/' . $row['id']),
            'user' => Html::encode((string)$row['userLabel']),
            'app' => Html::encode((string)$this->formatter()->appName($row)),
            'method' => Html::encode($row['method']),
            'capability' => Html::encode((string)$row['capability']),
            'outcome' => Html::encode($this->outcomeLabel($row['outcome'])),
            'elements' => is_array($elements) ? count($elements) : 0,
            'duration' => $row['durationMs'] !== null ? Html::encode(Craft::t('mcp-activity', '{ms} ms', ['ms' => (int)$row['durationMs']])) : '',
        ];
    }

    private function formatDate(string $value): string
    {
        $date = DateTimeHelper::toDateTime($value);

        return $date !== false ? Craft::$app->getFormatter()->asDatetime($date, 'short') : $value;
    }

    /**
     * The error text as logged, with the plugin's own messages for a missing response translated for display.
     * Only protocol errors can carry them; a tool's own error text is shown as the tool sent it.
     *
     * @param array<string, mixed> $call
     */
    private function errorMessage(array $call): ?string
    {
        $message = $call['errorMessage'];
        if ($call['outcome'] !== 'protocolError') {
            return $message;
        }

        return match ($message) {
            'No readable response' => Craft::t('mcp-activity', 'No readable response'),
            'No response' => Craft::t('mcp-activity', 'No response'),
            default => $message,
        };
    }

    private function outcomeLabel(string $outcome): string
    {
        return match ($outcome) {
            'success' => Craft::t('mcp-activity', 'Success'),
            'toolError' => Craft::t('mcp-activity', 'Tool error'),
            'protocolError' => Craft::t('mcp-activity', 'Protocol error'),
            default => $outcome,
        };
    }

    /**
     * The elements without an owner first, then each owner's nested elements under the owner's chip.
     *
     * @param array<mixed> $items
     * @return list<array{ownerHtml: ?string, elements: list<array<string, mixed>>}>
     */
    private function elementGroups(array $items): array
    {
        $groups = ['' => ['ownerHtml' => null, 'elements' => []]];
        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }
            $ownerId = isset($item['ownerId']) ? (int)$item['ownerId'] : null;
            $key = (string)$ownerId;
            if ($ownerId !== null && !isset($groups[$key])) {
                $siteId = isset($item['siteId']) ? (int)$item['siteId'] : null;
                $groups[$key] = ['ownerHtml' => $this->formatter()->ownerHtml($ownerId, $siteId), 'elements' => []];
            }
            $groups[$key]['elements'][] = $this->elementDetails($item);
        }

        return array_values(array_filter($groups, fn(array $group) => $group['elements'] !== []));
    }

    /**
     * @param array<string, mixed> $item
     * @return array{action: string, elementHtml: string, draftHtml: ?string, revisionHtml: ?string, site: ?string}
     */
    private function elementDetails(array $item): array
    {
        $type = (string)($item['type'] ?? '');
        $siteId = isset($item['siteId']) ? (int)$item['siteId'] : null;
        $canonicalId = (int)($item['canonicalId'] ?? $item['elementId'] ?? 0);
        $elementId = (int)($item['elementId'] ?? $canonicalId);
        $isDraft = ($item['draftId'] ?? null) !== null;

        return [
            'action' => match ($item['action'] ?? '') {
                'saved' => Craft::t('mcp-activity', 'Saved'),
                'deleted' => Craft::t('mcp-activity', 'Deleted'),
                'restored' => Craft::t('mcp-activity', 'Restored'),
                default => (string)($item['action'] ?? ''),
            },
            'elementHtml' => $this->formatter()->elementHtml($type, $canonicalId, $siteId),
            'draftHtml' => $isDraft ? $this->formatter()->elementHtml($type, $elementId, $siteId) : null,
            'revisionHtml' => ($item['revisionId'] ?? null) !== null ? $this->formatter()->elementHtml($type, (int)$item['revisionId'], $siteId) : null,
            'site' => $siteId !== null ? Craft::$app->getSites()->getSiteById($siteId, true)?->getUiLabel() : null,
        ];
    }
}
