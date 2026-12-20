<div class="template-picker-field" id="$ID" $AttributesHTML data-page-id="$PageID">
    <% if $hasTemplates %>
        <%-- Client-side search. The input has no name, so it is never submitted with the page form. --%>
        <div class="template-picker__search">
            <label class="template-picker__search-label" for="{$ID}_search">Search templates</label>
            <div class="template-picker__search-controls">
                <input type="search"
                       id="{$ID}_search"
                       class="template-picker__search-input form-control no-change-track"
                       placeholder="Title or description"
                       autocomplete="off"
                       aria-describedby="{$ID}_search_status" />
                <button type="button"
                        class="template-picker__search-clear btn btn-outline-secondary"
                        aria-label="Clear search"
                        hidden>Clear</button>
            </div>
            <div class="template-picker__search-status" id="{$ID}_search_status" role="status" aria-live="polite"></div>
        </div>

        <%-- Full-width scrollable template list --%>
        <div class="template-picker__grid">
            <% loop $GroupedTemplates %>
                <% if $Title %>
                    <h4 class="template-picker__group-title">$Title</h4>
                <% end_if %>
                <% loop $Templates %>
                <label class="template-picker__card<% if $IsSelected %> template-picker__card--selected<% end_if %>"
                       for="{$Top.ID}_template_{$ID}"
                       data-template-id="$ID"
                       data-search-text="$SearchText.ATT"
                       tabindex="0">
                    <input type="radio"
                           id="{$Top.ID}_template_{$ID}"
                           name="$Top.Name"
                           value="$ID"
                           class="template-picker__radio"
                           <% if $IsSelected %>checked<% end_if %> />
                    
                    <%-- Left column: Image preview --%>
                    <div class="template-picker__preview">
                        <% if $HasThumbnail %>
                            <img src="$ThumbnailURL" 
                                 alt="$Title preview" 
                                 class="template-picker__thumbnail" 
                                 loading="lazy" />
                        <% else %>
                            <div class="template-picker__placeholder">
                                <span class="font-icon-block-layout" aria-hidden="true"></span>
                            </div>
                        <% end_if %>
                    </div>
                    
                    <%-- Right column: Title, Description, Preview, Meta --%>
                    <div class="template-picker__content">
                        <h3 class="template-picker__title">$Title</h3>
                        <% if $Description %>
                            <div class="template-picker__description">$Description.LimitCharacters(120)</div>
                        <% end_if %>
                        <span class="template-picker__meta">$ElementCount block<% if $ElementCount != 1 %>s<% end_if %></span>
                        <a href="$PreviewLink"
                           class="template-picker__preview-link"
                           title="Preview template">
                            <span class="font-icon-eye" aria-hidden="true"></span> Preview
                        </a>
                    </div>
                </label>
                <% end_loop %>
            <% end_loop %>
        </div>
        
        <%-- Sticky Apply button at bottom --%>
        <div class="template-picker__actions">
            <button type="button" 
                    class="template-picker__apply-btn btn btn-primary"
                    aria-describedby="{$ID}_template_status"
                    disabled>
                <span class="template-picker__apply-icon font-icon-plus-circled" aria-hidden="true"></span>
                <span class="template-picker__apply-label">Apply Template to Page</span>
            </button>
            <span class="template-picker__status" id="{$ID}_template_status" aria-live="polite"></span>
        </div>
    <% else %>
        <div class="template-picker__empty">
            <span class="font-icon-block-layout template-picker__empty-icon" aria-hidden="true"></span>
            <p>No templates available.</p>
            <p class="template-picker__empty-hint">Create templates in the <a href="{$AdminURL}">Element Templates</a> section.</p>
        </div>
    <% end_if %>
</div>
