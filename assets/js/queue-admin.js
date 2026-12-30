/**
 * Queue Admin JavaScript
 */

(function($) {
    'use strict';

    const QueueAdmin = {
        saved: '',

        init: function() {
            this.bindEvents();
            this.trackChanges();
            this.checkQueueLock();
        },

        bindEvents: function() {
            $('#pdg-preview-btn').on('click', this.handlePreview.bind(this));
            $('#pdg-start-btn').on('click', this.handleStart.bind(this));
            $('#pdg-pause-btn').on('click', this.handlePause.bind(this));
            $('#pdg-confirm-start').on('click', this.startConfirmed.bind(this));
            $('#pdg-confirm-cancel').on('click', function() {
                $('#pdg-confirm').hide();
                $('#pdg-start-btn').prop('disabled', false).trigger('focus');
            });
            $('.pdg-undo-btn').on('click', this.handleUndo.bind(this));
        },

        // Start works from the saved queue, so compare the form with how it loaded.
        readForm: function() {
            return $('#post').find('#title, [name^="pdg_"]').not('[name="pdg_queue_nonce"]').serialize();
        },

        // Taken now, not on window load: that event may already have fired.
        trackChanges: function() {
            this.saved = this.readForm();
            $('#post').on('change input', '#title, [name^="pdg_"]', function() {
                if (QueueAdmin.isDirty()) {
                    $('#pdg-confirm').hide();
                    $('#pdg-start-btn').prop('disabled', false);
                } else {
                    $('#pdg-start-message').hide();
                }
            });
        },

        isDirty: function() {
            return this.readForm() !== this.saved;
        },

        showMessage: function(message) {
            $('#pdg-start-message').show().find('p').text(message);
        },

        checkQueueLock: function() {
            // Check if another queue is processing
            $.ajax({
                url: pdgQueue.ajaxUrl,
                type: 'POST',
                data: {
                    action: 'pdg_check_queue_lock',
                    nonce: pdgQueue.nonce
                },
                success: function(response) {
                    if (response.success && response.data.has_lock) {
                        $('#pdg-start-btn').prop('disabled', true);
                        
                        const $notice = $('<div class="notice notice-warning inline"><p>' + 
                            'Another queue is currently processing. Please wait for it to complete.' + 
                            '</p></div>');
                        $('.pdg-queue-preview').prepend($notice);
                    }
                }
            });
        },

        handlePreview: function(e) {
            e.preventDefault();

            const $btn = $(e.currentTarget);
            const queueId = $btn.data('queue-id');

            // Disable button and show loading
            $btn.prop('disabled', true);
            $('#pdg-preview-loading').show();
            $('#pdg-preview-content').hide();

            $.ajax({
                url: pdgQueue.ajaxUrl,
                type: 'POST',
                data: {
                    action: 'pdg_preview_queue',
                    nonce: pdgQueue.nonce,
                    queue_id: queueId
                },
                success: function(response) {
                    if (response.success) {
                        QueueAdmin.renderPreview(response.data);
                    } else {
                        alert(pdgQueue.i18n.previewError + ': ' + (response.data.message || pdgQueue.i18n.error));
                    }
                },
                error: function() {
                    alert(pdgQueue.i18n.previewError);
                },
                complete: function() {
                    $btn.prop('disabled', false);
                    $('#pdg-preview-loading').hide();
                }
            });
        },

        renderPreview: function(data) {
            // Update stats
            $('#pdg-preview-products').text(data.product_count);
            $('#pdg-preview-templates').text(data.template_count);
            $('#pdg-preview-total').text(data.total_generations);

            // Render product preview table
            if (data.preview_products && data.preview_products.length > 0) {
                const $tbody = $('#pdg-preview-tbody');
                $tbody.empty();

                data.preview_products.forEach(function(product) {
                    const templateNames = product.templates.map(function(tid) {
                        return '<code>' + tid + '</code>';
                    }).join(', ');

                    const $row = $('<tr>' +
                        '<td><a href="' + product.edit_link + '" target="_blank">' + 
                        product.name + '</a></td>' +
                        '<td>' + templateNames + '</td>' +
                        '</tr>');

                    $tbody.append($row);
                });

                $('.pdg-preview-table-wrapper').show();
            }

            $('#pdg-preview-content').show();
        },

        // Show what the run will do, counted now, before anything starts.
        handleStart: function(e, keepMessage) {
            e.preventDefault();

            const $btn = $(e.currentTarget);
            if (!keepMessage) {
                $('#pdg-start-message').hide();
            }

            if (this.isDirty() || $btn.data('unsaved')) {
                this.showMessage(pdgQueue.i18n.unsaved);
                return;
            }

            $btn.prop('disabled', true);
            $.ajax({
                url: pdgQueue.ajaxUrl,
                type: 'POST',
                data: {
                    action: 'pdg_preview_queue',
                    nonce: pdgQueue.nonce,
                    queue_id: $btn.data('queue-id')
                },
                success: function(response) {
                    if (!response.success) {
                        QueueAdmin.showMessage(response.data.message || pdgQueue.i18n.error);
                        $btn.prop('disabled', false);
                        return;
                    }
                    const $list = $('#pdg-confirm ul').empty();
                    response.data.confirm.lines.forEach(function(line) {
                        $('<li>').text(line).appendTo($list);
                    });
                    $('#pdg-confirm-start').toggle(response.data.confirm.products > 0).data('fingerprint', response.data.confirm.fingerprint);
                    $('#pdg-confirm').show().trigger('focus');
                },
                error: function() {
                    QueueAdmin.showMessage(pdgQueue.i18n.startError);
                    $btn.prop('disabled', false);
                }
            });
        },

        startConfirmed: function(e) {
            e.preventDefault();

            if (this.isDirty()) {
                $('#pdg-confirm').hide();
                $('#pdg-start-btn').prop('disabled', false);
                this.showMessage(pdgQueue.i18n.unsaved);
                return;
            }

            const $confirm = $(e.currentTarget).prop('disabled', true);
            const fail = function(message) {
                $('#pdg-confirm').hide();
                $confirm.prop('disabled', false);
                $('#pdg-start-btn').prop('disabled', false);
                QueueAdmin.showMessage(message);
            };

            $.ajax({
                url: pdgQueue.ajaxUrl,
                type: 'POST',
                data: {
                    action: 'pdg_start_queue',
                    nonce: pdgQueue.nonce,
                    queue_id: $('#pdg-start-btn').data('queue-id'),
                    fingerprint: $confirm.data('fingerprint')
                },
                success: function(response) {
                    if (response.success) {
                        $('#pdg-confirm').hide();
                        QueueAdmin.showMessage(response.data.message);
                        setTimeout(function() {
                            window.location.reload();
                        }, 1500);
                    } else if (response.data.code === 'stale_confirmation') {
                        // Show what a Start would do now.
                        fail(response.data.message);
                        $('#pdg-start-btn').trigger('click', [true]);
                    } else {
                        fail(pdgQueue.i18n.startError + ': ' + (response.data.message || pdgQueue.i18n.error));
                    }
                },
                error: function() {
                    fail(pdgQueue.i18n.startError);
                }
            });
        },

        handleUndo: function(e) {
            e.preventDefault();

            if (!confirm(pdgQueue.i18n.confirmUndo)) {
                return;
            }

            const $btn = $(e.currentTarget);
            const label = $btn.text();
            $btn.text(pdgQueue.i18n.undoing);
            $('.pdg-undo-btn').prop('disabled', true);

            const next = function(after) {
                $.ajax({
                    url: pdgQueue.ajaxUrl,
                    type: 'POST',
                    data: {
                        action: 'pdg_undo_run',
                        nonce: pdgQueue.nonce,
                        queue_id: $btn.data('queue-id'),
                        run: $btn.data('run'),
                        after: after
                    },
                    success: function(response) {
                        if (response.success && response.data.next) {
                            next(response.data.next);
                            return;
                        }
                        if (!response.success && response.data.code === 'pdg_run_finishing') {
                            // Nothing was restored: say so beside the button and let them try again.
                            $('.pdg-undo-wait').remove();
                            $('<div class="notice notice-warning inline pdg-undo-wait"><p></p></div>')
                                .find('p').text(response.data.message).end()
                                .insertAfter($btn.closest('p'));
                            $btn.text(label);
                            $('.pdg-undo-btn').prop('disabled', false);
                            return;
                        }
                        if (!response.success) {
                            alert(pdgQueue.i18n.undoError + ': ' + (response.data.message || pdgQueue.i18n.error));
                        }
                        window.location.reload();
                    },
                    error: function() {
                        alert(pdgQueue.i18n.undoError);
                        window.location.reload();
                    }
                });
            };
            next(0);
        },

        handlePause: function(e) {
            e.preventDefault();

            if (!confirm(pdgQueue.i18n.confirmPause)) {
                return;
            }

            const $btn = $(e.currentTarget);
            const queueId = $('#pdg-start-btn').data('queue-id');

            // Disable button and show loading
            $btn.prop('disabled', true).text('Pausing...');

            $.ajax({
                url: pdgQueue.ajaxUrl,
                type: 'POST',
                data: {
                    action: 'pdg_pause_queue',
                    nonce: pdgQueue.nonce,
                    queue_id: queueId
                },
                success: function(response) {
                    if (response.success) {
                        // Show success message and reload
                        const $notice = $('<div class="notice notice-info is-dismissible"><p>' + 
                            response.data.message + 
                            '</p></div>');
                        
                        $('.pdg-queue-preview').prepend($notice);

                        setTimeout(function() {
                            window.location.reload();
                        }, 1500);
                    } else {
                        alert(pdgQueue.i18n.pauseError + ': ' + (response.data.message || pdgQueue.i18n.error));
                        $btn.prop('disabled', false).text('Pause Queue');
                    }
                },
                error: function() {
                    alert(pdgQueue.i18n.pauseError);
                    $btn.prop('disabled', false).text('Pause Queue');
                }
            });
        }
    };

    // Initialize on document ready
    $(document).ready(function() {
        QueueAdmin.init();
    });

})(jQuery);
