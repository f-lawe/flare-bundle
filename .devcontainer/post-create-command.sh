#!/bin/bash

cd
sudo chown -R docker:docker /workspaces/flare-bundle

# Copy config files from host
if [ -f /tmp/host/.bashrc ]; then
    sudo install -o docker -g docker -m 0644 \
        /tmp/host/.bashrc \
        /home/docker/.bashrc

    echo "✅ Copied: /tmp/host/.bashrc → /home/docker/.bashrc"
fi

# Fix .ssh folder permissions
if [ -d ~/.ssh ]; then
    chmod 600 ~/.ssh/*
fi

# History persistence
sudo chown -R docker:docker ~/.bash

if [ ! -f ~/.bash/history ]; then
  touch ~/.bash/history
fi

chmod 600 ~/.bash/history
rm -f ~/.bash_history
ln -s ~/.bash/history ~/.bash_history
