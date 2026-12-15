import { describe, expect, it } from 'vitest';
import { mount } from '@vue/test-utils';
import { defineComponent } from 'vue';
import ApprovalReturnDialog from './ApprovalReturnDialog.vue';

// The dialog renders into a portal; these stubs render its parts in place
const Pass = defineComponent({ template: '<div><slot /></div>' });
const global = {
    stubs: {
        Dialog: Pass,
        DialogContent: Pass,
        DialogHeader: Pass,
        DialogTitle: Pass,
        DialogDescription: Pass,
        DialogFooter: Pass,
    },
};

function mountDialog(mode: 'return' | 'reopen') {
    return mount(ApprovalReturnDialog, {
        props: { open: true, description: 'Jo gets this day back.', name: 'Jo', mode },
        global,
    });
}

describe('ApprovalReturnDialog', () => {
    it('requires a comment to return', async () => {
        const wrapper = mountDialog('return');
        const textarea = wrapper.get('[data-testid="approval_return_comment"]');
        const confirm = () => wrapper.get('[data-testid="approval_return_confirm"]');

        expect(textarea.attributes('placeholder')).toBe(
            'What needs fixing? Jo gets this by email.'
        );
        expect(confirm().text()).toBe('Return to Jo');
        expect(confirm().attributes('disabled')).toBeDefined();

        await textarea.setValue('   ');
        expect(confirm().attributes('disabled')).toBeDefined();

        await textarea.setValue('  Move the kickoff to Acme ');
        expect(confirm().attributes('disabled')).toBeUndefined();
        await confirm().trigger('click');
        expect(wrapper.emitted('confirm')).toEqual([['Move the kickoff to Acme']]);
    });

    it('keeps the comment optional to reopen', async () => {
        const wrapper = mountDialog('reopen');
        const confirm = wrapper.get('[data-testid="approval_return_confirm"]');

        expect(confirm.text()).toBe('Reopen');
        expect(confirm.attributes('disabled')).toBeUndefined();
        await confirm.trigger('click');
        expect(wrapper.emitted('confirm')).toEqual([[null]]);
    });
});
