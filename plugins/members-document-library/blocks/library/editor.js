/* The Document Library block. The server renders it, here and on the page. */
( ( { blocks, blockEditor, components, element, i18n, serverSideRender } ) => {
    const el = element.createElement;
    const { __ } = i18n;
    const name = 'members-document-library/library';
    const domain = 'members-document-library';
    // WordPress 6.5 exports the component itself, and later versions may wrap it.
    const ServerSideRender = serverSideRender.ServerSideRender ?? serverSideRender.default ?? serverSideRender;

    blocks.registerBlockType( name, {
        edit: ( { attributes, setAttributes } ) => el(
            'div',
            blockEditor.useBlockProps(),
            el(
                blockEditor.InspectorControls,
                {},
                el(
                    components.PanelBody,
                    { title: __( 'Library', domain ) },
                    el( components.SelectControl, {
                        label: __( 'Layout', domain ),
                        value: attributes.layout,
                        options: [
                            { value: 'table', label: __( 'Table', domain ) },
                            { value: 'grid', label: __( 'Grid', domain ) },
                            { value: 'folders', label: __( 'Folders', domain ) },
                        ],
                        onChange: ( layout ) => setAttributes( { layout } ),
                    } ),
                    el( components.SelectControl, {
                        label: __( 'Starting folder', domain ),
                        value: attributes.folder,
                        options: [ { value: '', label: __( 'All folders', domain ) }, ...( window.membersDocumentLibraryFolders ?? [] ) ],
                        onChange: ( folder ) => setAttributes( { folder } ),
                    } ),
                    el( components.RangeControl, {
                        label: __( 'Documents per page', domain ),
                        value: attributes.per_page,
                        min: 1,
                        max: 100,
                        onChange: ( value ) => setAttributes( { per_page: value ?? 20 } ),
                    } )
                )
            ),
            // Links and fields in the preview would only get in the way of selecting the block.
            el( 'div', { inert: '' }, el( ServerSideRender, { block: name, attributes } ) )
        ),
        save: () => null,
    } );
} )( window.wp );
