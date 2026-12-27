import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import vm from 'node:vm';
import {webcrypto} from 'node:crypto';

const script=readFileSync(new URL('../assets/js/app.js',import.meta.url),'utf8');
const calls=script.slice(script.indexOf('    const callModal ='),script.lastIndexOf('})();'));
const queue=[];
function client(id) {
    const nodes={}, candidates=[];
    const track={enabled:true,stop(){this.stopped=true}};
    const stream={getTracks:()=>[track],getAudioTracks:()=>[track]};
    class Peer {
        addTrack(){}
        close(){}
        async createOffer(){return {type:'offer'}}
        async createAnswer(){return {type:'answer'}}
        async setLocalDescription(){this.onicecandidate({candidate:{candidate:'ice-'+id}})}
        async setRemoteDescription(desc){this.remoteDescription=desc}
        async addIceCandidate(value){assert.ok(this.remoteDescription); candidates.push(value.candidate)}
    }
    const ctx={window:{RTCPeerConnection:Peer,addEventListener(){}},RTCPeerConnection:Peer,
        navigator:{mediaDevices:{getUserMedia:async()=>stream}},crypto:webcrypto,
        RTCSessionDescription:class {constructor(x){return x}},RTCIceCandidate:class {constructor(x){return x}},
        apiPost:async(_,msg)=>{queue.push({...msg,sender_id:id});return {ok:true}},
        PulseUI:{toast(){}},document:{getElementById:name=>nodes[name]={hidden:true,addEventListener(k,fn){this[k]=fn}}}};
    vm.runInNewContext(calls,ctx);
    return {start:ctx.startWebRtcCall,signal:ctx.window.handleWebRtcSignal,nodes,candidates,track};
}
const a=client(1),b=client(2);
await a.start(2,'Bob',true);
const offer=queue.shift();
assert.equal(offer.type,'offer');
await b.signal(offer);
await b.signal(queue.shift());
assert.deepEqual(b.candidates,[]);
await b.signal({...offer,sender_id:99,type:'hangup'});
assert.equal(b.nodes.webrtcCallModal.hidden,false);
await b.nodes.acceptCallBtn.click();
assert.deepEqual(b.candidates,['ice-1']);
await a.signal(queue.shift());
await a.signal(queue.shift());
assert.deepEqual(a.candidates,['ice-2']);
a.nodes.toggleMuteCallBtn.click();
assert.equal(a.track.enabled,false);
a.nodes.hangupCallBtn.click();
await b.signal(queue.shift());
assert.ok(a.track.stopped && b.track.stopped && b.nodes.webrtcCallModal.hidden);
console.log('PASS offer, buffered ICE, unrelated hangup, accept, answer, mute and cleanup');
