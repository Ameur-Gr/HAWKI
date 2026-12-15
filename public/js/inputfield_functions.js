let isApplyingModel = false;
let currentModelId = null;

const SELECTED_MODEL_STORAGE_KEY = 'definedModel';

function getConversationModelStorageKey(slug) {
    return `definedModel:${slug}`;
}

function readStoredModelId(key) {
    try {
        return localStorage.getItem(key);
    } catch (error) {
        console.warn('Could not read the stored model', error);
        return null;
    }
}

function writeStoredModelId(key, modelId) {
    try {
        localStorage.setItem(key, modelId);
    } catch (error) {
        console.warn('Could not store the selected model', error);
    }
}

function removeStoredModelId(key) {
    try {
        localStorage.removeItem(key);
    } catch (error) {
        console.warn('Could not remove the stored model', error);
    }
}

function getActiveConversationSlug() {
    return window.oldUiMessageHistory?.conversationSlug || '';
}

function resolveAiModel(modelId) {
    if (!modelId) {
        return null;
    }
    return window.getAiModel(modelId);
}

/**
 * Applies a model to the composer without treating it as an explicit user pick.
 * The guard keeps a restore from being persisted as a new selection.
 * @param {AiModel|null|undefined} model
 */
function applyModelWithoutPersisting(model) {
    if (!model) {
        return;
    }
    currentModelId = model.model_id;
    isApplyingModel = true;
    try {
        window.oldUiBridge.triggerLoadInitialModel(model);
    } finally {
        isApplyingModel = false;
    }
}

/**
 * Stores an explicit user selection globally (used as the default for new
 * chats) and for the active conversation, so each conversation keeps its own
 * model.
 * @param {string} modelId
 */
function rememberModelSelection(modelId) {
    if (!modelId) {
        return;
    }
    writeStoredModelId(SELECTED_MODEL_STORAGE_KEY, modelId);
    const slug = getActiveConversationSlug();
    if (slug) {
        writeStoredModelId(getConversationModelStorageKey(slug), modelId);
    }
}

/**
 * Restores the model that belongs to a conversation. When the conversation has
 * no stored model yet, the currently active model is snapshotted as its
 * starting point. Later changes in other conversations will not affect it.
 * @param {string} slug
 */
function applyModelForConversation(slug) {
    if (!slug) {
        return;
    }

    const storageKey = getConversationModelStorageKey(slug);
    let storedModelId = readStoredModelId(storageKey);

    if (storedModelId) {
        const storedModel = resolveAiModel(storedModelId);
        if (!storedModel) {
            // The model is no longer available. Forget it and fall back to the
            // current/default model instead of leaving the conversation stuck.
            removeStoredModelId(storageKey);
            storedModelId = null;
        }
    }

    if (!storedModelId) {
        // First time this conversation is opened since per-conversation model
        // memory was introduced: take a snapshot of the model that is active
        // right now. This keeps existing conversations on their current model
        // and gives each conversation an independent starting point.
        const fallbackModel = resolveAiModel(currentModelId)
            || resolveAiModel(readStoredModelId(SELECTED_MODEL_STORAGE_KEY))
            || window.getSystemModel('default');

        if (!fallbackModel) {
            return;
        }

        writeStoredModelId(storageKey, fallbackModel.model_id);
        applyModelWithoutPersisting(fallbackModel);
        return;
    }

    const storedModel = resolveAiModel(storedModelId);
    if (storedModel) {
        applyModelWithoutPersisting(storedModel);
    }
}

/**
 * Stores the model that is currently active for a conversation. Used when a new
 * conversation is created, so it starts with the model the user had selected.
 * @param {string} slug
 */
function persistCurrentModelForConversation(slug) {
    if (!slug) {
        return;
    }

    const model = resolveAiModel(currentModelId)
        || resolveAiModel(readStoredModelId(SELECTED_MODEL_STORAGE_KEY))
        || window.getSystemModel('default');

    if (model) {
        writeStoredModelId(getConversationModelStorageKey(slug), model.model_id);
    }
}

window.applyModelForConversation = applyModelForConversation;
window.persistCurrentModelForConversation = persistCurrentModelForConversation;

function initializeInputField() {

    window.oldUiBridge.onCurrentChatModelIdUpdate(newModelId => {
        if (!newModelId) {
            return;
        }

        currentModelId = newModelId;

        // Restoring a conversation's model also emits this event. Do not treat
        // that as a fresh user selection.
        if (isApplyingModel) {
            return;
        }

        rememberModelSelection(newModelId);
    });
    window.oldUiBridge.onExportTrigger(type => {
        switch (type) {
            case 'print':
                exportPrintPage();
                break;
            case 'pdf':
                exportAsPDF();
                break;
            case 'json':
                exportAsJson();
                break;
            case 'csv':
                exportAsCsv();
                break;
            case 'word':
                exportAsWord();
                break;
        }
    });

    window.oldUiBridge.onContextReady(() => {
        // If a conversation was already loaded before the composer context was
        // ready, restore that conversation's model now that the listener exists.
        const activeSlug = getActiveConversationSlug();
        if (activeSlug) {
            applyModelForConversation(activeSlug);
            return;
        }

        let model = resolveAiModel(readStoredModelId(SELECTED_MODEL_STORAGE_KEY));
        if (!model && readStoredModelId(SELECTED_MODEL_STORAGE_KEY)) {
            // The model the user selected is no longer available. Forget it and
            // fall back to the configured default model.
            removeStoredModelId(SELECTED_MODEL_STORAGE_KEY);
        }

        if (!model) {
            model = window.getSystemModel('default');
        }

        // Do not treat the automatically applied model as a user selection.
        // Only an explicit pick is persisted and reused for new chats.
        applyModelWithoutPersisting(model);
    });

    window.oldUiBridge.onImproveMessage(async (data) => {
        return await requestPromptImprovement(data.message, data.systemPrompt);
    });
}


function resizeInputField(inputField) {
    inputField.style.height = 'auto';
    inputField.style.height = inputField.scrollHeight + 'px';
    inputField.scrollTop = inputField.scrollHeight;
    inputField.scrollTo(inputField.scrollTop, (inputField.scrollTop + inputField.scrollHeight));
}
