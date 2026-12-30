/**
 * Product Data Generator - Admin Scripts
 *
 * @package ProductDataGenerator
 */

(function($) {
    'use strict';

    // Track pending requests to prevent page reload race condition
    let pendingRequests = 0;
    let needsReload = false;

    $(document).ready(function() {
        
        /**
         * Handle Generate button clicks
         */
        $(document).on('click', '.pdg-generate-btn', function(e) {
            e.preventDefault();
            
            const $button = $(this);
            const $item = $button.closest('.pdg-template-item');
            const $status = $item.find('.pdg-status');
            const $result = $item.find('.pdg-result');
            const $resultContent = $item.find('.pdg-result-content');
            
            const templateId = $button.data('template-id');
            const productId = $button.data('product-id');

            // Reset status
            $status.removeClass('success error').text('');
            $result.hide();
            
            // Add loading state
            $item.addClass('is-loading');
            $button.prop('disabled', true);
            $status.text(pdgAdmin.i18n.generating);

            // Increment pending request counter
            pendingRequests++;

            // Make AJAX request
            $.ajax({
                url: pdgAdmin.ajaxUrl,
                type: 'POST',
                data: {
                    action: 'pdg_generate_content',
                    nonce: pdgAdmin.nonce,
                    product_id: productId,
                    template_id: templateId
                },
                success: function(response) {
                    if (response.success) {
                        if (response.data.draft_mode) {
                            const message = response.data.drafts.length
                                ? pdgAdmin.i18n.draftSaved
                                : pdgAdmin.i18n.noDrafts;
                            $status.addClass('success').text(message);
                            return;
                        }
                        if (response.data.needs_apply) {
                            // Built-in fields: nothing is saved until Apply.
                            $status.addClass('success').text(pdgAdmin.i18n.success);
                            $resultContent.val(response.data.content);
                            $item.data('needs-apply', true);
                            $result.slideDown();
                            return;
                        }
                        // Check if this is an auto-apply template (custom templates that handle their own saving)
                        const autoApplyTemplates = pdgAdmin.autoApplyTemplates || [];
                        
                        if (autoApplyTemplates.includes(templateId)) {
                            // For auto-apply templates, just show success and update timestamp
                            $status.addClass('success').text('✓ Applied successfully!');
                            
                            // Mark that we need to reload, but don't reload yet if there are pending requests
                            needsReload = true;
                            
                            // Show a more prominent success notice
                            if (pendingRequests > 1) {
                                showNotice('Content generated and applied successfully! Waiting for other requests...', 'success');
                            } else {
                                showNotice('Content generated and applied successfully! Reloading...', 'success');
                            }
                            
                        } else {
                            // For manual templates (description, short description, etc), show preview
                            $status.addClass('success').text(pdgAdmin.i18n.success);
                            
                            markGenerated($item);
                            
                            // Show result for manual application
                            $resultContent.val(response.data.content);
                            $result.slideDown();
                            
                            // Store content for apply action
                            $item.data('generated-content', response.data.content);
                        }
                        
                    } else {
                        // Show error status
                        const errorMsg = response.data && response.data.message 
                            ? response.data.message 
                            : pdgAdmin.i18n.error;
                        $status.addClass('error').text(errorMsg);
                        
                        console.error('Generation error:', response);
                    }
                },
                error: function(xhr, status, error) {
                    $status.addClass('error').text(pdgAdmin.i18n.error + ': ' + error);
                    console.error('AJAX error:', xhr, status, error);
                },
                complete: function() {
                    // Remove loading state
                    $item.removeClass('is-loading');
                    $button.prop('disabled', false);
                    
                    // Decrement pending request counter
                    pendingRequests--;
                    
                    // If all requests are complete and we need to reload, do it now
                    if (pendingRequests === 0 && needsReload) {
                        setTimeout(function() {
                            location.reload();
                        }, 1000);
                    }
                }
            });
        });

        /**
         * Handle Apply button clicks
         */
        $(document).on('click', '.pdg-apply-btn', function(e) {
            e.preventDefault();
            
            const $button = $(this);
            const $item = $button.closest('.pdg-template-item');
            const templateId = $item.data('template-id');

            if ($item.data('needs-apply')) {
                applyBuiltIn($button, $item, templateId);
                return;
            }

            const content = $item.data('generated-content');

            if (!content) {
                alert('No content to apply.');
                return;
            }

            // For custom templates, try to find a matching field or fire custom event
            if (applyCustomTemplateContent(templateId, content)) {
                showNotice('Content applied successfully!', 'success');
            } else {
                // Copy to clipboard as fallback
                copyToClipboard(content);
                showNotice('Content copied to clipboard!', 'info');
            }

            // Hide result area
            $item.find('.pdg-result').slideUp();
        });

        /**
         * Save one built-in field, then show the saved value in the editor
         */
        function applyBuiltIn($button, $item, templateId) {
            const editorId = { product_description: 'content', product_short_description: 'excerpt' }[templateId];
            if (editorId && String(getEditorContent(editorId) || '').trim() !== '' && !confirm(pdgAdmin.i18n.confirmApply)) {
                return;
            }

            const $status = $item.find('.pdg-status');
            const fail = function(message) {
                $status.removeClass('success').addClass('error').text(message || pdgAdmin.i18n.applyError);
            };

            $button.prop('disabled', true);
            $.ajax({
                url: pdgAdmin.ajaxUrl,
                type: 'POST',
                data: {
                    action: 'pdg_apply_content',
                    nonce: pdgAdmin.nonce,
                    product_id: $item.find('.pdg-generate-btn').data('product-id'),
                    template_id: templateId,
                    content: $item.find('.pdg-result-content').val()
                },
                success: function(response) {
                    if (!response.success) {
                        fail(response.data && response.data.message);
                        return;
                    }
                    if (editorId) {
                        setEditorContent(editorId, response.data.content);
                    } else {
                        setSeoFields(response.data.seo, response.data.meta_keys);
                    }
                    markGenerated($item);
                    $status.removeClass('error').addClass('success').text(pdgAdmin.i18n.applied);
                    $item.find('.pdg-result').slideUp();
                },
                error: function() {
                    fail();
                },
                complete: function() {
                    $button.prop('disabled', false);
                }
            });
        }

        function markGenerated($item) {
            const $lastGenerated = $item.find('.pdg-last-generated');
            if ($lastGenerated.length) {
                $lastGenerated.text('Generated just now');
            } else {
                $item.find('.pdg-template-header').append('<span class="pdg-last-generated">Generated just now</span>');
            }
        }

        /**
         * Handle Cancel button clicks
         */
        $(document).on('click', '.pdg-cancel-btn', function(e) {
            e.preventDefault();
            
            const $item = $(this).closest('.pdg-template-item');
            $item.find('.pdg-result').slideUp();
        });

        /**
         * TinyMCE, only while its Visual tab is showing. In Text mode it is hidden and stale.
         */
        function visualEditor(editorId) {
            const editor = typeof tinymce !== 'undefined' && tinymce.get(editorId);
            return editor && !editor.isHidden() ? editor : null;
        }

        /**
         * What the person currently sees in the editor, saved or not
         */
        function getEditorContent(editorId) {
            const editor = visualEditor(editorId);
            if (editor) {
                return editor.getContent();
            }
            if ($('#' + editorId).length) {
                return $('#' + editorId).val();
            }
            const blocks = window.wp && wp.data && wp.data.select('core/editor');
            return editorId === 'content' && blocks ? blocks.getEditedPostContent() : '';
        }

        /**
         * Show saved content in the classic editor (either tab) or the block editor
         */
        function setEditorContent(editorId, content) {
            const editor = visualEditor(editorId);
            if (editor) {
                const autop = window.switchEditors && window.switchEditors.wpautop;
                editor.setContent(autop ? autop(content) : content);
            } else if (!$('#' + editorId).length && editorId === 'content' && window.wp && wp.data && wp.data.dispatch('core/editor')) {
                wp.data.dispatch('core/editor').editPost({ content: content });
                return;
            }
            $('#' + editorId).val(content);
        }

        /**
         * Put saved SEO values into the SEO plugin's screen, so Update does not bring old ones back
         */
        function setSeoFields(seo, metaKeys) {
            const yoast = window.wp && wp.data && wp.data.dispatch('yoast-seo/editor');
            const has = function(field) {
                return Object.prototype.hasOwnProperty.call(seo, field);
            };
            if (yoast) {
                const data = {};
                if (has('meta_title')) {
                    data.title = seo.meta_title;
                }
                if (has('meta_description')) {
                    data.description = seo.meta_description;
                }
                if (yoast.updateData && Object.keys(data).length) {
                    yoast.updateData(data);
                }
                if (yoast.setFocusKeyword && has('focus_keyword')) {
                    yoast.setFocusKeyword(seo.focus_keyword);
                }
            }
            const rank = window.wp && wp.data && wp.data.dispatch('rank-math');
            if (rank) {
                if (has('meta_title') && rank.updateTitle) {
                    rank.updateTitle(seo.meta_title);
                }
                if (has('meta_description') && rank.updateDescription) {
                    rank.updateDescription(seo.meta_description);
                }
                if (has('focus_keyword') && rank.updateKeywords) {
                    rank.updateKeywords(seo.focus_keyword);
                }
            }
            Object.keys(metaKeys).forEach(function(field) {
                const key = metaKeys[field];
                // Yoast's hidden inputs post on Update.
                $('#' + key.replace(/^_/, '')).val(seo[field]);
                // So does the Custom Fields box, even when it is hidden.
                $('#the-list input[name$="[key]"]').filter(function() {
                    return this.value === key;
                }).each(function() {
                    $('[name="' + this.name.replace('[key]', '[value]') + '"]').val(seo[field]);
                });
            });
        }

        /**
         * Apply custom template content
         * Fires a custom event that other plugins can hook into
         */
        function applyCustomTemplateContent(templateId, content) {
            // Fire custom event
            const event = new CustomEvent('pdg_apply_content', {
                detail: {
                    templateId: templateId,
                    content: content
                }
            });
            
            document.dispatchEvent(event);
            
            // Check if event was handled
            if (event.defaultPrevented) {
                return true;
            }
            
            // Try to find a matching meta field
            const $metaField = $('[name="_' + templateId + '"], [name="' + templateId + '"]');
            if ($metaField.length) {
                $metaField.val(content);
                return true;
            }
            
            return false;
        }

        /**
         * Copy text to clipboard
         */
        function copyToClipboard(text) {
            const $temp = $('<textarea>');
            $('body').append($temp);
            $temp.val(text).select();
            document.execCommand('copy');
            $temp.remove();
        }

        /**
         * Show admin notice
         */
        function showNotice(message, type) {
            type = type || 'success';
            
            const $notice = $('<div class="notice notice-' + type + ' is-dismissible"><p>' + message + '</p></div>');
            
            $('.pdg-metabox').before($notice);
            
            // Auto-dismiss after 3 seconds
            setTimeout(function() {
                $notice.fadeOut(function() {
                    $(this).remove();
                });
            }, 3000);
        }

    });

})(jQuery);
