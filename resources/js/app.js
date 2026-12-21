import './bootstrap';
import { installEvidenceProcessing } from './evidence-processing';
import '../css/semantic-ui.css';
import '../css/target-assistance.css';
import { installTargetAssistance } from './target-assistance';

import Alpine from 'alpinejs';
import { installBrowserApi } from './browser-api';
import { installDashboardRefresh } from './dashboard-refresh';
import { notificationMenu } from './notification-menu';
import { aiChat } from './ai-chat';
import { planningParentSelection } from './planning-parent-selection';
import { pcrRatings } from './pcr-ratings';
import { assignmentReview, assignmentStatus } from './assignment-review';
import { installWorkspaceUi } from './workspace-ui';
import { installActionButtons } from './action-buttons';
import { installWorkspacePages } from './workspace-pages';

installWorkspaceUi();

window.Alpine = Alpine;
Alpine.data('aiChat', aiChat);
Alpine.data('notificationMenu', notificationMenu);
Alpine.data('planningParentSelection', planningParentSelection);
Alpine.data('pcrRatings', pcrRatings);
Alpine.data('assignmentReview', assignmentReview);
Alpine.data('assignmentStatus', assignmentStatus);

Alpine.data('searchableSelect', (options, initialValue = '') => ({
    options,
    value: String(initialValue ?? ''),
    search: '',
    open: false,
    init() { this.restoreLabel(); },
    get filteredOptions() {
        const query = this.search.trim().toLocaleLowerCase();
        const matches = query && !this.value
            ? this.options.filter(option => option.label.toLocaleLowerCase().includes(query))
            : this.options;
        return matches;
    },
    onInput() {
        const selected = this.options.find(option => String(option.value) === this.value);
        if (!selected || this.search !== selected.label) this.value = '';
        this.open = true;
    },
    select(option) {
        this.value = String(option.value);
        this.search = option.label;
        this.open = false;
    },
    clear() {
        this.value = '';
        this.search = '';
        this.open = false;
    },
    restoreLabel() {
        const selected = this.options.find(option => String(option.value) === this.value);
        this.search = selected?.label ?? '';
    },
}));

Alpine.start();
installBrowserApi(Alpine);
installDashboardRefresh(Alpine);
installActionButtons();
installWorkspacePages();
installTargetAssistance();
installEvidenceProcessing();
