(function (blocks, element, serverSideRender, i18n) {
	var createElement = element.createElement;

	blocks.registerBlockType('penn-onetrust/footer-compliance', {
		apiVersion: 3,
		title: i18n.__('Penn Footer Compliance', 'penn-onetrust'),
		description: i18n.__('Displays Penn compliance footer navigation managed through menus or network governance.', 'penn-onetrust'),
		category: 'widgets',
		icon: 'admin-links',
		supports: {
			html: false,
		},
		edit: function () {
			return createElement(serverSideRender, {
				block: 'penn-onetrust/footer-compliance',
			});
		},
		save: function () {
			return null;
		},
	});
})(window.wp.blocks, window.wp.element, window.wp.serverSideRender, window.wp.i18n);