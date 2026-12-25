<?php

require_once __DIR__ . '/../core/BaseController.php';
require_once __DIR__ . '/../core/PluginManager.php';
require_once __DIR__ . '/../services/ai/AiKnowledgeService.php';
require_once __DIR__ . '/../services/ai/CloudAiService.php';

class AiKnowledgeController extends BaseController
{
    public static function index(): void
    {
        requireLogin();
        requireModulePermission('ai_knowledge', 'view');

        $pluginEnabled = PluginManager::isEnabled('ai-knowledge');
        $effectiveRole = userEffectiveRole();
        $csrfToken = getCSRFToken();
        $message = '';
        $error = '';
        $ask_result = null;
        try {
            AiKnowledgeService::ensureBuiltIn();   // the PBX Assistant's guides (en, tr)
        } catch (\Throwable) {
        }

        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            if (!static::verifyCsrf()) {
                $error = t('common.invalid_csrf');
            } elseif (!$pluginEnabled) {
                $error = t('ai_knowledge.plugin_disabled', 'AI Knowledge plugin is disabled.');
            } else {
                $action = (string) ($_POST['action'] ?? '');
                try {
                    $changed = 0;
                    if ($action === 'save_collection') {
                        requireModulePermission('ai_knowledge', 'edit');
                        $text = (string) ($_POST['content_text'] ?? '');
                        if (isset($_FILES['txt_file']) && is_array($_FILES['txt_file']) && (int) ($_FILES['txt_file']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
                            $f = $_FILES['txt_file'];
                            if ((int) ($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK
                                || empty($f['tmp_name']) || !is_uploaded_file((string) $f['tmp_name'])) {
                                throw new \InvalidArgumentException(t('ai_knowledge.err_text'));
                            }
                            $size = (int) ($f['size'] ?? 0);
                            $fname = (string) ($f['name'] ?? '');
                            if ($size <= 0 || $size > AiKnowledgeService::MAX_TXT_BYTES
                                || strtolower((string) pathinfo($fname, PATHINFO_EXTENSION)) !== 'txt') {
                                throw new \InvalidArgumentException('Only .txt files up to 2 MB are supported.');
                            }
                            $rawUpload = (string) file_get_contents((string) $f['tmp_name']);
                            $text = AiKnowledgeService::validateTxt($fname, $rawUpload);
                        }
                        $id = (int) ($_POST['id'] ?? 0);
                        if (is_array($_POST['allowed_roles'] ?? null)) {
                            $roles = array_map('strval', $_POST['allowed_roles']);
                        } elseif ($id > 0 && ($existingCol = AiKnowledgeService::collection($id)) !== null) {
                            $decodedRoles = json_decode((string) ($existingCol['allowed_roles_json'] ?? ''), true);
                            $roles = is_array($decodedRoles) && $decodedRoles !== [] ? array_map('strval', $decodedRoles) : ['*'];
                        } else {
                            $roles = ['*'];
                        }
                        session_write_close();
                        $changed = AiKnowledgeService::saveWithText($id, (string) ($_POST['name'] ?? ''),
                            (string) ($_POST['description'] ?? ''), $text, (string) ($_POST['embedding_binding'] ?? ''), $roles);
                        $message = t('common.saved', 'Saved.');
                    } elseif ($action === 'delete_collection') {
                        requireModulePermission('ai_knowledge', 'delete');
                        $changed = (int) ($_POST['id'] ?? 0);
                        AiKnowledgeService::deleteCollection($changed);
                        $message = t('common.deleted', 'Deleted.');
                    } elseif ($action === 'reindex_collection') {
                        requireModulePermission('ai_knowledge', 'edit');
                        session_write_close();
                        AiKnowledgeService::reindexCollection((int) ($_POST['id'] ?? 0));
                        $message = t('common.saved', 'Saved.');
                    } elseif ($action === 'ask_test') {
                        requireModulePermission('ai_knowledge', 'view');
                        session_write_close();
                        $colId = (int) ($_POST['collection_id'] ?? 0);
                        $ask_result = AiKnowledgeService::askWithContext(trim((string) ($_POST['question'] ?? '')), $effectiveRole,
                            $colId > 0 ? $colId : null, trim((string) ($_POST['llm_binding'] ?? '')));
                    }
                    if ($changed > 0) {
                        require_once __DIR__ . '/../services/ai/BuiltinAiAgentService.php';
                        BuiltinAiAgentService::markCollectionChanged($changed);
                    }
                } catch (AiGatewayException $e) {
                    $error = $e->userMessage();
                } catch (\InvalidArgumentException|\RuntimeException $e) {
                    $error = mb_substr($e->getMessage(), 0, 300);
                } catch (\Throwable $e) {
                    error_log('AiKnowledgeController error: ' . $e->getMessage());
                    $error = t('common.action_failed', 'Operation failed.');
                }
            }
        }

        $accounts = ['embed' => [], 'llm' => []];
        try {
            foreach (CloudAiService::forPage() as $info) {
                foreach (array_keys($accounts) as $cap) {
                    if (!empty($info['configured']) && in_array($cap, $info['caps'] ?? [], true)) {
                        $accounts[$cap]['cloud:' . $info['id']] = (string) $info['title'];
                    }
                }
            }
        } catch (\Throwable) {
        }
        $collections = array_values(array_filter(
            AiKnowledgeService::collections(),
            static fn (array $c): bool => AiKnowledgeService::canRoleAccess($c, $effectiveRole)
        ));
        foreach ($collections as &$c) {
            $c['content_text'] = AiKnowledgeService::text((int) $c['id']);
        }
        unset($c);

        static::renderPage('ai_knowledge/index', [
            'plugin_enabled' => $pluginEnabled,
            'collections' => $collections,
            'edit_id' => (int) ($_GET['edit'] ?? 0),
            'accounts' => $accounts,
            'ask_result' => $ask_result,
            'csrf_token' => $csrfToken,
        ], ['title' => t('ai_knowledge.title', 'Knowledge Base'), 'message' => $message, 'error' => $error]);
    }
}
