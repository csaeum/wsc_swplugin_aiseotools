import template from './sw-cms-el-config-wsc-subcategory-columns.html.twig';

export default {
    template,

    mixins: [
        Shopware.Mixin.getByName('cms-element'),
    ],

    created() {
        this.createdComponent();
    },

    methods: {
        createdComponent() {
            this.initElementConfig('wsc-subcategory-columns');
        },

        emitUpdate() {
            this.$emit('element-update', this.element);
        },
    },
};
