import Component from 'flarum/common/Component';
import { extend } from 'flarum/common/extend';
import app from 'flarum/forum/app';
import DiscussionListPane from 'flarum/forum/components/DiscussionListPane';

function hotEdgeRtl(event) {
    if (event.clientX >= document.documentElement.clientWidth * 0.95) {
        app.pane.show();
    }
}

export default function () {
    // Core's left-edge handler is private. Keep its list setup (including
    // delayed rendering and keyboard focus) but register only the right edge.
    DiscussionListPane.prototype.oncreate = function (vnode) {
        Component.prototype.oncreate.call(this, vnode);
        document.addEventListener('mousemove', hotEdgeRtl);
        this.setupList(vnode);
    };

    extend(DiscussionListPane.prototype, 'onremove', function () {
        document.removeEventListener('mousemove', hotEdgeRtl);
    });
}